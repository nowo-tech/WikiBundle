<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange;

use InvalidArgumentException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\DependencyInjection\Configuration;
use Nowo\WikiBundle\Dto\WikiImportReport;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Interchange\Json\WikiJsonExportImporter;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Service\WikiInvalidIconException;
use Nowo\WikiBundle\Service\WikiPageArchivedException;
use Nowo\WikiBundle\Service\WikiPageIconService;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Util\WikiSlugger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_key_exists;
use function array_pop;
use function array_reverse;
use function count;
use function is_string;
use function min;
use function sprintf;

/**
 * Imports Outline/Notion Markdown trees into a wiki space; 2.11.0: and JSON outline exports, attachments included
 * ({@see WikiJsonExportImporter}).
 *
 * Logs start / success / failure of every import (space slug, format, counters; never page content).
 */
final readonly class WikiDocumentImporter
{
    /**
     * Wires the archive, detection, parsing, conversion and persistence services used by the import.
     *
     * @param WikiArchiveHelper $archiveHelper extracts ZIP sources to a temporary directory
     * @param WikiFormatDetector $formatDetector detects the export layout when the format is Auto
     * @param WikiDocumentTreeReader $treeReader reads the export tree into document nodes
     * @param WikiMarkdownConverter $markdownConverter converts Markdown bodies to HTML
     * @param WikiPageRepositoryInterface $pageRepository looks up existing pages by slug
     * @param WikiPageService $pageService creates pages and appends revisions
     * @param WikiSlugger $slugger derives and validates page slugs
     * @param LoggerInterface|null $logger logger (defaults to a NullLogger)
     * @param string $editorType `nowo_wiki.editor.type` (1.11): with `markdown` the Markdown bodies are stored as
     *                           Markdown revisions, otherwise they are converted to HTML
     * @param WikiPageIconService|null $icons 1.38: writes the `wiki_icon` of the front matter (null: ignored)
     * @param WikiJsonExportImporter|null $jsonImporter 2.11.0: imports JSON outline exports (null: refused)
     */
    public function __construct(
        private WikiArchiveHelper $archiveHelper,
        private WikiFormatDetector $formatDetector,
        private WikiDocumentTreeReader $treeReader,
        private WikiMarkdownConverter $markdownConverter,
        private WikiPageRepositoryInterface $pageRepository,
        private WikiPageService $pageService,
        private WikiSlugger $slugger,
        ?LoggerInterface $logger = null,
        private string $editorType = Configuration::EDITOR_TIPTAP,
        private ?WikiPageIconService $icons = null,
        private ?WikiJsonExportImporter $jsonImporter = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    private LoggerInterface $logger;

    /**
     * Imports a Markdown directory tree or ZIP archive into the given space.
     *
     * @param WikiSpace $space target space
     * @param string $sourcePath directory or ZIP archive path
     * @param WikiInterchangeFormat $format source format (Auto detects it)
     * @param object $author application user recorded as revision author
     * @param bool $updateExisting append a revision to pages whose slug already exists
     * @param bool $dryRun count changes without writing anything
     * @param array<string, true>|null $readablePageIds ids of the pages the importing user may read (1.13.2, audit
     *                                                  DJ-L1; null: every page, e.g. the CLI). Other pages are never
     *                                                  matched, updated or used as parents: their slug is "not
     *                                                  available" and a document asking for them is refused; in such an import a `wiki_parent` that
     *                                                  does not exist is refused the same way
     * @param array<string, true>|null $editablePageIds 2.11.0 (audit ZKU-I-1), JSON outline exports only: ids of the
     *                                                  pages the importing user may edit (null: every page). Another
     *                                                  existing page is skipped: not updated, given attachments or used
     *                                                  as a parent. The Markdown import does not use it (as before)
     *
     * @throws WikiInterchangeException when the source is neither a directory nor a ZIP archive
     *
     * @return WikiImportReport counters and per-document messages
     */
    public function import(
        WikiSpace $space,
        string $sourcePath,
        WikiInterchangeFormat $format,
        object $author,
        bool $updateExisting = false,
        bool $dryRun = false,
        ?array $readablePageIds = null,
        ?array $editablePageIds = null,
    ): WikiImportReport {
        $logContext = [
            'bundle'          => 'nowo_wiki',
            'action'          => 'import',
            'space'           => $space->getSlug(),
            'format'          => $format->value,
            'update_existing' => $updateExisting,
            'dry_run'         => $dryRun,
        ];
        $this->logger->info('Wiki import started.', $logContext);

        try {
            $report = $this->doImport($space, $sourcePath, $format, $author, $updateExisting, $dryRun, $readablePageIds, $editablePageIds);
        } catch (Throwable $exception) {
            $this->logger->error('Wiki import failed.', $logContext + ['exception_class' => $exception::class]);

            throw $exception;
        }

        $this->logger->info('Wiki import finished.', $logContext + [
            'created'              => $report->created,
            'updated'              => $report->updated,
            'skipped'              => $report->skipped,
            'failed'               => $report->failed,
            'attachments_imported' => $report->attachmentsImported,
            'attachments_skipped'  => $report->attachmentsSkipped,
        ]);

        return $report;
    }

    /**
     * The Markdown documents of a ZIP archive, as {@see self::import()} would read them (1.21, for the quota check). An
     * upper bound of the pages it creates: a document may later be skipped, update an existing page or fail.
     *
     * @param string $zipPath ZIP archive path
     * @param WikiInterchangeFormat $format source format (Auto detects it)
     *
     * @throws WikiInterchangeException when the archive cannot be read, as in {@see self::import()}
     */
    public function countDocuments(string $zipPath, WikiInterchangeFormat $format): int
    {
        if ($this->isJsonZip($zipPath, $format)) {
            $jsonImporter = $this->jsonImporter();
            $workingPath  = $this->archiveHelper->extractZip($zipPath, true);

            try {
                return $jsonImporter->countDocuments($workingPath);
            } finally {
                // @igor-ignore - Not shared worker service state.
                $this->archiveHelper->removeDirectory($workingPath);
            }
        }

        $workingPath = $this->archiveHelper->extractZip($zipPath);

        try {
            return count($this->treeReader->read($workingPath, $format === WikiInterchangeFormat::Auto ? $this->formatDetector->detect($workingPath) : $format));
        } finally {
            // @igor-ignore - Not shared worker service state.
            $this->archiveHelper->removeDirectory($workingPath);
        }
    }

    /**
     * @param array<string, true>|null $readablePageIds
     * @param array<string, true>|null $editablePageIds
     */
    private function doImport(
        WikiSpace $space,
        string $sourcePath,
        WikiInterchangeFormat $format,
        object $author,
        bool $updateExisting,
        bool $dryRun,
        ?array $readablePageIds,
        ?array $editablePageIds,
    ): WikiImportReport {
        $report      = new WikiImportReport();
        $cleanupDir  = null;
        $workingPath = $sourcePath;

        if ($this->archiveHelper->isZipPath($sourcePath)) {
            if ($this->isJsonZip($sourcePath, $format)) {
                return $this->importJson($space, $this->archiveHelper->extractZip($sourcePath, true), true, $author, $updateExisting, $dryRun, $readablePageIds, $editablePageIds, $report);
            }
            $workingPath = $this->archiveHelper->extractZip($sourcePath);
            $cleanupDir  = $workingPath;
        } elseif (!is_dir($sourcePath)) {
            throw new WikiInterchangeException('Import source must be a directory or ZIP archive.');
        } elseif ($format === WikiInterchangeFormat::OutlineJson || ($format === WikiInterchangeFormat::Auto && $this->jsonImporter?->isJsonExport($sourcePath) === true)) {
            return $this->importJson($space, $sourcePath, false, $author, $updateExisting, $dryRun, $readablePageIds, $editablePageIds, $report);
        }

        try {
            $resolvedFormat = $format === WikiInterchangeFormat::Auto
                ? $this->formatDetector->detect($workingPath)
                : $format;

            $nodes = $this->treeReader->read($workingPath, $resolvedFormat);
            // 1.15.1: the README.md index of a wiki export is not a page; say so instead of skipping it silently.
            $index = $this->treeReader->exportIndex($workingPath);
            if ($index !== null) {
                ++$report->skipped;
                $report->addMessage(sprintf('%s: wiki export index, skipped.', $index));
            }

            // Audit GV-L3: everything is in memory now. A fatal error below skips the finally: leave nothing behind.
            if ($cleanupDir !== null) {
                // @igor-ignore - Not shared worker service state.
                $this->archiveHelper->removeDirectory($cleanupDir);
            }

            if ($nodes === []) {
                $report->addMessage('No Markdown documents found in import source.');

                return $report;
            }

            /** @var array<string, WikiPage> $pathMap */
            $pathMap = [];
            /** @var array<string, WikiPage> $slugMap */
            $slugMap = [];
            /** @var array<string, true> $hiddenSlugs pages the user may not read: never matched, updated or parents */
            $hiddenSlugs = [];
            foreach ($this->pageRepository->findActiveBySpace($space) as $existingPage) {
                if ($readablePageIds !== null && !isset($readablePageIds[$existingPage->getId()])) {
                    $hiddenSlugs[$existingPage->getSlug()] = true;

                    continue;
                }
                $slugMap[$existingPage->getSlug()] = $existingPage;
            }

            /** @var array<string, string> $failed what each failed document is called, by its path and by its slug */
            $failed = [];
            foreach ($this->parentsFirst($nodes) as $node) {
                try {
                    $this->importNode(
                        $space,
                        $node,
                        $author,
                        $pathMap,
                        $slugMap,
                        $hiddenSlugs,
                        $failed,
                        $readablePageIds !== null,
                        $updateExisting,
                        $dryRun,
                        $report,
                    );
                } catch (InvalidArgumentException $exception) {
                    $slug = $this->requestedSlug($node);
                    // The page of the root folder ('') is nobody's parent by its path.
                    if ($node->relativePath !== '') {
                        $failed['path:' . $node->relativePath] = $slug ?? $node->relativePath;
                    }
                    if ($slug !== null) {
                        $failed['slug:' . $slug] = $slug;
                    }
                    ++$report->failed;
                    $report->addMessage(sprintf('%s: %s', $node->relativePath ?: 'root', $exception->getMessage()));
                }
            }
        } finally {
            if ($cleanupDir !== null) {
                // @igor-ignore - Not shared worker service state.
                $this->archiveHelper->removeDirectory($cleanupDir);
            }
        }

        return $report;
    }

    /**
     * 2.11.0: whether a ZIP archive is read as a JSON outline export: asked for, or detected by its entry names. Asked
     * for without the JSON importer, it is refused before anything is extracted.
     *
     * @throws WikiInterchangeException when the JSON outline format is asked for and the importer is missing
     */
    private function isJsonZip(string $zipPath, WikiInterchangeFormat $format): bool
    {
        if ($format === WikiInterchangeFormat::OutlineJson) {
            $this->jsonImporter();

            return true;
        }

        return $format === WikiInterchangeFormat::Auto && $this->jsonImporter instanceof WikiJsonExportImporter && $this->archiveHelper->isJsonExport($zipPath);
    }

    /**
     * @throws WikiInterchangeException without the JSON importer
     */
    private function jsonImporter(): WikiJsonExportImporter
    {
        return $this->jsonImporter ?? throw new WikiInterchangeException('The JSON outline import is not available.');
    }

    /**
     * 2.11.0: imports a JSON outline export from a directory, removing it afterwards when it is an extracted archive.
     *
     * @param array<string, true>|null $readablePageIds
     * @param array<string, true>|null $editablePageIds
     */
    private function importJson(
        WikiSpace $space,
        string $directory,
        bool $extracted,
        object $author,
        bool $updateExisting,
        bool $dryRun,
        ?array $readablePageIds,
        ?array $editablePageIds,
        WikiImportReport $report,
    ): WikiImportReport {
        try {
            $this->jsonImporter()->import($space, $directory, $author, $updateExisting, $dryRun, $readablePageIds, $report, $editablePageIds);
        } finally {
            if ($extracted) {
                // @igor-ignore - Not shared worker service state.
                $this->archiveHelper->removeDirectory($directory);
            }
        }

        return $report;
    }

    /**
     * 2.17.0: puts a document whose parent comes later in the same import right after it; the others keep their order.
     *
     * Only the documents decide the order, never the pages of the space. The parent of a document is the one
     * {@see self::importNode()} looks for: the page of its folder or, without one, its `wiki_parent`. Documents with one
     * slug are one page and keep their order: the later ones follow the first, and a sub-page follows them all. In a
     * cycle of parents the first document keeps its place, so its parent is missing, as before.
     *
     * @param list<WikiDocumentNode> $nodes
     *
     * @return list<WikiDocumentNode>
     */
    private function parentsFirst(array $nodes): array
    {
        /** @var array<int, int> $after the document each document has to follow */
        $after  = [];
        $byPath = [];
        $bySlug = [];
        foreach ($nodes as $i => $node) {
            $byPath[$node->relativePath] = $i;
            $slug                        = $this->requestedSlug($node);
            if ($slug === null) {
                continue;
            }
            if (isset($bySlug[$slug])) {
                $after[$i] = $bySlug[$slug];
            }
            $bySlug[$slug] = $i;
        }
        foreach ($nodes as $i => $node) {
            if (isset($after[$i])) {
                continue;
            }
            $parent = (string) $node->parentRelativePath !== '' ? $byPath[$node->parentRelativePath] ?? null : null;
            $parent ??= $node->parentSlug !== null ? $bySlug[$node->parentSlug] ?? null : null;
            if ($parent !== null) {
                $after[$i] = $parent;
            }
        }

        /** @var array<int, int> $seen the walk that met each document */
        $seen = [];
        foreach ($nodes as $start => $_) {
            for ($i = $start; $i !== null && !isset($seen[$i]); $i = $after[$i] ?? null) {
                $seen[$i] = $start;
            }
            if ($i === null || $seen[$i] !== $start) {
                continue;
            }
            // This walk came back to $i: a cycle. Its first document waits for nobody.
            $first = $i;
            for ($next = $after[$i]; $next !== $i; $next = $after[$next]) {
                $first = min($first, $next);
            }
            unset($after[$first]);
        }

        $ordered = [];
        $done    = [];
        $waiting = [];
        foreach ($nodes as $i => $_) {
            if (isset($after[$i]) && !isset($done[$after[$i]])) {
                $waiting[$after[$i]][] = $i;

                continue;
            }
            for ($stack = [$i]; $stack !== [];) {
                $next        = array_pop($stack);
                $done[$next] = true;
                $ordered[]   = $nodes[$next];
                foreach (array_reverse($waiting[$next] ?? []) as $child) {
                    $stack[] = $child;
                }
            }
        }

        return $ordered;
    }

    /** The slug the import asks for a document, or null when its title gives none (the document is refused later). */
    private function requestedSlug(WikiDocumentNode $node): ?string
    {
        try {
            return $node->slug ?? $this->slugger->slugify($node->title ?? 'Untitled');
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param array<string, WikiPage> $pathMap
     * @param array<string, WikiPage> $slugMap
     * @param array<string, true> $hiddenSlugs
     * @param array<string, string> $failed the documents of this import that failed: `path:…` and `slug:…` => name
     * @param bool $strictParents a `wiki_parent` that is not imported or readable, or a parent document that failed
     *                            (2.17.0), fails the document too (a user's import) instead of attaching the page at the
     *                            top level (the CLI, which reports a parent document that failed)
     */
    private function importNode(
        WikiSpace $space,
        WikiDocumentNode $node,
        object $author,
        array &$pathMap,
        array &$slugMap,
        array $hiddenSlugs,
        array $failed,
        bool $strictParents,
        bool $updateExisting,
        bool $dryRun,
        WikiImportReport $report,
    ): void {
        $title = $node->title ?? 'Untitled';
        $slug  = $node->slug ?? $this->slugger->slugify($title);
        // DJ-L1: a page the user may not read is never overwritten, matched or renamed around (no duplicate slug).
        if (isset($hiddenSlugs[$slug])) {
            throw new WikiInterchangeException(sprintf('Slug "%s" is not available.', $slug));
        }
        $slug = $this->ensureUniqueSlug($space, $slug, $slugMap, $node->slug !== null);

        $parent        = null;
        $missingParent = null;
        if ($node->parentRelativePath !== null && $node->parentRelativePath !== '' && isset($pathMap[$node->parentRelativePath])) {
            $parent = $pathMap[$node->parentRelativePath];
        } elseif ($node->parentSlug !== null && isset($slugMap[$node->parentSlug])) {
            $parent = $slugMap[$node->parentSlug];
        } elseif ($node->parentSlug !== null && ($strictParents || isset($hiddenSlugs[$node->parentSlug]))) {
            // A hidden parent and (for a user's import) a missing one read the same: no existence oracle.
            throw new WikiInterchangeException(sprintf('Parent "%s" is not available.', $node->parentSlug));
        } else {
            // 2.17.0: no parent on purpose, or one whose document failed? A folder without a document is neither.
            $missingParent = $failed['path:' . $node->parentRelativePath] ?? $failed['slug:' . $node->parentSlug] ?? null;
            if ($missingParent !== null && $strictParents) {
                throw new WikiInterchangeException(sprintf('Parent "%s" is not available.', $missingParent));
            }
        }

        [$content, $format] = Configuration::storesMarkdown($this->editorType)
            ? [$node->markdownBody, WikiPageRevision::FORMAT_MARKDOWN]
            : [$this->markdownConverter->markdownToHtml($node->markdownBody), WikiPageRevision::FORMAT_HTML];

        if (isset($slugMap[$slug])) {
            if (!$updateExisting) {
                ++$report->skipped;
                $report->addMessage(sprintf('Skipped existing page "%s".', $slug));
                $pathMap[$node->relativePath] = $slugMap[$slug];

                return;
            }

            if ($dryRun) {
                ++$report->updated;
                $pathMap[$node->relativePath] = $slugMap[$slug];

                return;
            }

            $page = $slugMap[$slug];
            $this->pageService->saveRevision($page, $title, $content, $author, $format);
            $this->importIcon($page, $node, $report);
            ++$report->updated;
            $pathMap[$node->relativePath] = $page;

            return;
        }

        if ($missingParent !== null) {
            $report->addMessage(sprintf('%s: Parent "%s" is not available; imported at the top level.', $node->relativePath ?: 'root', $missingParent));
        }

        if ($dryRun) {
            ++$report->created;
            $pathMap[$node->relativePath] = new WikiPage($space, $slug, $title, $parent);
            // Later documents may name it as their wiki_parent, as in a real run.
            $slugMap[$slug] = $pathMap[$node->relativePath];

            return;
        }

        $page                         = $this->pageService->create($space, $title, $content, $author, $parent, $slug, $format);
        $slugMap[$slug]               = $page;
        $pathMap[$node->relativePath] = $page;
        $this->importIcon($page, $node, $report);
        ++$report->created;
    }

    /**
     * 1.38: the `wiki_icon` of the front matter (absent: the icon is kept; empty: cleared), checked against the allowed
     * prefixes by {@see WikiPageIconService}. An icon that is not allowed is left out with a message; the page is kept.
     */
    private function importIcon(WikiPage $page, WikiDocumentNode $node, WikiImportReport $report): void
    {
        if (!$this->icons instanceof WikiPageIconService || !array_key_exists('wiki_icon', $node->meta)) {
            return;
        }
        $icon = $node->meta['wiki_icon'];
        if (($icon !== null && !is_string($icon)) || !$this->icons->isAllowed($icon)) {
            $report->addMessage(sprintf('Ignored the icon of page "%s": not an allowed icon name.', $page->getSlug()));

            return;
        }
        try {
            // @igor-ignore - WikiPageIconService is stateless: setIcon() writes the page row, the service keeps nothing.
            $this->icons->setIcon($page, $icon);
        } catch (WikiInvalidIconException|WikiPageArchivedException|WikiPageNotFoundException|TransientStorageFailure) {
            // Audit QY-L2: the page is imported (committed); only its icon is missing. 1.41 (audit SM-I2): only the icon
            // service's refusals, not every InvalidArgumentException (an ORM error is not a missing icon).
            $report->addMessage(sprintf('Could not save the icon of page "%s"; the page was imported without it.', $page->getSlug()));
        }
    }

    /**
     * @param array<string, WikiPage> $slugMap
     */
    private function ensureUniqueSlug(WikiSpace $space, string $slug, array $slugMap, bool $preserveRequestedSlug): string
    {
        if (!$this->slugger->isValid($slug)) {
            throw new WikiInterchangeException('Invalid slug in import document.');
        }

        if (isset($slugMap[$slug])) {
            return $slug;
        }

        if ($this->pageRepository->countBySpaceAndSlug($space, $slug) === 0) {
            return $slug;
        }

        if ($preserveRequestedSlug) {
            throw new WikiInterchangeException(sprintf('Slug "%s" is not available.', $slug));
        }

        $base = $slug;
        $i    = 2;
        while (isset($slugMap[$slug]) || $this->pageRepository->countBySpaceAndSlug($space, $slug) > 0) {
            $slug = $base . '-' . $i;
            ++$i;
        }

        return $slug;
    }
}
