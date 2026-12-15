<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Attachment\WikiAttachmentRejectedException;
use Nowo\WikiBundle\Attachment\WikiAttachmentService;
use Nowo\WikiBundle\DependencyInjection\Configuration;
use Nowo\WikiBundle\Dto\WikiImportReport;
use Nowo\WikiBundle\Entity\WikiAttachment;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Interchange\WikiInterchangeException;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Repository\WikiAttachmentRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Service\WikiInvalidSlugException;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Util\WikiSlugger;
use RuntimeException;

use function array_reverse;
use function count;
use function hash_file;
use function rtrim;
use function sprintf;
use function strlen;
use function substr;

/**
 * 2.11.0: imports a JSON outline export (already on disk, see {@see WikiJsonExportReader}) into a wiki space.
 *
 * - Hierarchy: parents first whatever the order of the file; a parent missing from the export makes a top-level page,
 *   a parent cycle is broken at the first document met (both reported); a document whose parent failed fails too.
 * - Slugs: from the titles, made unique in the space; a slug the importing user may not read is "not available" (as in
 *   the Markdown import, audit DJ-L1). The same export imported again finds the same slugs, so its pages are skipped
 *   (or, with "update existing", receive a revision): a re-import is idempotent.
 * - Bodies: ProseMirror → Markdown ({@see WikiProseMirrorMarkdownWriter}) → the wiki's own pipeline (Markdown stored as
 *   is, or converted to HTML; the page service sanitizes either). Internal links point at the imported pages.
 * - Attachments: each file of the export is stored once, for the first page that points at it, through
 *   {@see WikiAttachmentService} (its size, type sniffing, quota and scanner; same access as that page); every page
 *   pointing at it links to that copy (audit ZKU-L-2). At most `max_attachments_per_import` files are stored, and
 *   `max_attachments_per_page` for one page; the others are skipped, reported once. Unreferenced files are ignored. A
 *   new page with attachments gets two revisions: the text, then the text with its attachments (an attachment needs
 *   its page first).
 * - Access (audit ZKU-I-1): with the ids of the pages the importing user may edit, an existing page they may not edit
 *   is never updated, given attachments or used as a parent (its child documents fail, reported).
 *
 * Each page is written in its own transaction by the page and attachment services; nothing here clears or flushes an
 * entity manager. A page that fails is reported and the import goes on; a lock conflict
 * ({@see TransientStorageFailure}) ends it, and running it again resumes where it stopped (skipped pages). Stateless.
 */
final readonly class WikiJsonExportImporter
{
    /** Longest slug base taken from a title, so that a `-<n>` suffix still fits the 120-character column. */
    private const MAX_SLUG_BASE = 100;

    /** 2.11.0 (audit ZKU-L-2): default most files one import stores. */
    public const DEFAULT_MAX_ATTACHMENTS_PER_IMPORT = 10000;

    /** 2.11.0 (audit ZKU-L-2): default most files stored for one page. */
    public const DEFAULT_MAX_ATTACHMENTS_PER_PAGE = 200;

    /** Suffixes tried for a slug before the document fails. */
    private const MAX_SLUG_SUFFIX = 1000;

    /**
     * @param WikiJsonExportReader $reader reads the export from disk
     * @param WikiProseMirrorMarkdownWriter $writer ProseMirror → Markdown
     * @param WikiMarkdownConverter $markdownConverter Markdown → HTML (HTML editors)
     * @param WikiPageRepositoryInterface $pageRepository existing pages of the space
     * @param WikiPageService $pageService creates pages and appends revisions
     * @param WikiSlugger $slugger slugs from titles
     * @param WikiImportUrls $urls page and attachment URLs written into the bodies
     * @param WikiAttachmentService|null $attachmentService stores the files (null: attachments skipped)
     * @param WikiAttachmentRepositoryInterface|null $attachmentRepository finds a file already stored for an updated
     *                                                                     page (null: stored again)
     * @param bool $attachmentsEnabled `nowo_wiki.attachments.enabled` (off: attachments skipped)
     * @param string $editorType `nowo_wiki.editor.type`: Markdown editors store Markdown, the others HTML
     * @param int $maxDocumentBytes largest converted document, in bytes (`import_export.max_document_bytes`)
     * @param int $maxAttachmentsPerImport most files one import stores (`import_export.max_attachments_per_import`)
     * @param int $maxAttachmentsPerPage most files stored for one page (`import_export.max_attachments_per_page`)
     */
    public function __construct(
        private WikiJsonExportReader $reader,
        private WikiProseMirrorMarkdownWriter $writer,
        private WikiMarkdownConverter $markdownConverter,
        private WikiPageRepositoryInterface $pageRepository,
        private WikiPageService $pageService,
        private WikiSlugger $slugger,
        private WikiImportUrls $urls = new WikiImportUrls(),
        private ?WikiAttachmentService $attachmentService = null,
        private ?WikiAttachmentRepositoryInterface $attachmentRepository = null,
        private bool $attachmentsEnabled = false,
        private string $editorType = Configuration::EDITOR_TIPTAP,
        private int $maxDocumentBytes = WikiArchiveHelper::DEFAULT_MAX_DOCUMENT_BYTES,
        private int $maxAttachmentsPerImport = self::DEFAULT_MAX_ATTACHMENTS_PER_IMPORT,
        private int $maxAttachmentsPerPage = self::DEFAULT_MAX_ATTACHMENTS_PER_PAGE,
    ) {
    }

    /**
     * Whether a directory holds a JSON outline export ({@see WikiJsonExportReader::isJsonExport()}).
     *
     * @param string $directory export root
     */
    public function isJsonExport(string $directory): bool
    {
        return $this->reader->isJsonExport($directory);
    }

    /**
     * The documents of the export in a directory (the quota check's upper bound of the pages an import creates).
     *
     * @param string $directory export root
     *
     * @throws WikiInterchangeException when the export cannot be read
     */
    public function countDocuments(string $directory): int
    {
        return count($this->reader->read($directory)->documents);
    }

    /**
     * Imports the export of a directory into the space, adding to the report.
     *
     * @param WikiSpace $space target space
     * @param string $directory export root
     * @param object $author user recorded as revision author and uploader
     * @param bool $updateExisting append a revision to the pages whose slug already exists (else skip them)
     * @param bool $dryRun count without writing anything
     * @param array<string, true>|null $readablePageIds ids of the pages the importing user may read (null: every page)
     * @param WikiImportReport $report counters and messages
     * @param array<string, true>|null $editablePageIds ids of the pages the importing user may edit (null: every
     *                                                  page): any other existing page is skipped (audit ZKU-I-1)
     *
     * @throws WikiInterchangeException when the export cannot be read
     */
    public function import(
        WikiSpace $space,
        string $directory,
        object $author,
        bool $updateExisting,
        bool $dryRun,
        ?array $readablePageIds,
        WikiImportReport $report,
        ?array $editablePageIds = null,
    ): void {
        $export = $this->reader->read($directory);
        $report->failed += $export->failed;
        foreach ($export->failures as $failure) {
            $report->addMessage($failure);
        }
        if ($export->documents === []) {
            $report->addMessage('No documents found in the JSON export.');

            return;
        }

        /** @var array<string, WikiPage> $slugMap readable live pages of the space */
        $slugMap = [];
        /** @var array<string, true> $hiddenSlugs */
        $hiddenSlugs = [];
        foreach ($this->pageRepository->findActiveBySpace($space) as $existingPage) {
            if ($readablePageIds !== null && !isset($readablePageIds[$existingPage->getId()])) {
                $hiddenSlugs[$existingPage->getSlug()] = true;

                continue;
            }
            $slugMap[$existingPage->getSlug()] = $existingPage;
        }

        [$order, $parents] = $this->order($export, $report);
        $slugs             = $this->assignSlugs($space, $export, $order, $slugMap, $hiddenSlugs);

        $pageUrls = [];
        foreach ($order as $id) {
            $urlId = $export->documents[$id]->urlId;
            $url   = isset($slugs[$id]) && $urlId !== null ? $this->urls->pageUrl($space, $slugs[$id]) : null;
            if ($url !== null) {
                $pageUrls[$urlId] = $url;
            }
        }
        $links       = new WikiJsonLinkMap($pageUrls, [], $this->maxDocumentBytes);
        $attachments = new WikiJsonImportAttachments($this->maxAttachmentsPerImport, $this->maxAttachmentsPerPage);

        /** @var array<string, WikiPage> $pages imported (or matched) page of each document */
        $pages = [];
        foreach ($order as $id) {
            $document = $export->documents[$id];

            try {
                $slug = $slugs[$id] ?? throw new WikiInterchangeException('No slug is available for this title.');
                $page = $this->importDocument($space, $document, $slug, $parents[$id], $pages, $slugMap, $links, $attachments, $export, $directory, $author, $updateExisting, $dryRun, $editablePageIds, $report);
            } catch (InvalidArgumentException $exception) {
                ++$report->failed;
                $report->addMessage(sprintf('%s: %s', $document->title, $exception->getMessage()));

                continue;
            } catch (UniqueConstraintViolationException) {
                ++$report->failed;
                $report->addMessage(sprintf('%s: another write took its slug meanwhile; import it again.', $document->title));

                continue;
            }

            if ($page instanceof WikiPage) {
                $pages[$id] = $page;
            }
        }
    }

    /**
     * @param array<string, WikiPage> $pages
     * @param array<string, WikiPage> $slugMap
     * @param array<string, true>|null $editablePageIds
     *
     * @throws WikiInterchangeException when the parent failed or the converted body is too large
     * @throws UniqueConstraintViolationException when another create took the slug meanwhile (nothing written)
     *
     * @return WikiPage|null the page of the document, or null for an existing page that may not be edited (it is no
     *                       parent for the documents under it)
     */
    private function importDocument(
        WikiSpace $space,
        WikiJsonExportDocument $document,
        string $slug,
        ?string $parentId,
        array $pages,
        array &$slugMap,
        WikiJsonLinkMap $links,
        WikiJsonImportAttachments $stored,
        WikiJsonExport $export,
        string $directory,
        object $author,
        bool $updateExisting,
        bool $dryRun,
        ?array $editablePageIds,
        WikiImportReport $report,
    ): ?WikiPage {
        $parent = null;
        if ($parentId !== null) {
            $parent = $pages[$parentId] ?? throw new WikiInterchangeException(sprintf('Parent document "%s" was not imported.', $export->documents[$parentId]->title));
        }

        $existing = $slugMap[$slug] ?? null;
        if ($existing instanceof WikiPage && $editablePageIds !== null && !isset($editablePageIds[$existing->getId()])) {
            // Audit ZKU-I-1: neutral message, as for any existing page; not updated and not a parent.
            ++$report->skipped;
            $report->addMessage(sprintf('Skipped existing page "%s".', $slug));

            return null;
        }
        $attachments = $this->writer->attachmentIds($document->data);
        if ($existing instanceof WikiPage && !$updateExisting) {
            ++$report->skipped;
            $report->addMessage(sprintf('Skipped existing page "%s".', $slug));

            return $existing;
        }

        if ($dryRun) {
            $this->body($document, $links);
            $existing instanceof WikiPage ? ++$report->updated : ++$report->created;
            $this->countDryRunAttachments($slug, $attachments, $stored, $export, $directory, $report);

            return $slugMap[$slug] = $existing ?? new WikiPage($space, $slug, $document->title, $parent);
        }

        if (!$existing instanceof WikiPage) {
            [$content, $format] = $this->body($document, $links);
            $page               = $this->pageService->create($space, $document->title, $content, $author, $parent, $slug, $format);
            $slugMap[$slug]     = $page;
            ++$report->created;

            try {
                $urls = $this->storeAttachments($space, $page, $attachments, $stored, $export, $directory, $author, $report);
                if ($urls !== []) {
                    [$content, $format] = $this->body($document, $links->withAttachments($urls));
                    $this->pageService->saveRevision($page, $document->title, $content, $author, $format);
                }
            } catch (InvalidArgumentException $exception) {
                // The page is imported (committed); only the revision that links its attachments is missing.
                $report->addMessage(sprintf('%s: imported without its attachments (%s).', $slug, $exception->getMessage()));
            }

            return $page;
        }

        $urls               = $this->storeAttachments($space, $existing, $attachments, $stored, $export, $directory, $author, $report);
        [$content, $format] = $this->body($document, $links->withAttachments($urls));
        $this->pageService->saveRevision($existing, $document->title, $content, $author, $format);
        ++$report->updated;

        return $existing;
    }

    /**
     * The stored body of a document: Markdown for Markdown editors, HTML for the others.
     *
     * @throws WikiInterchangeException as soon as the converted Markdown is over the document limit (the writer stops
     *                                  there, audit ZKU-L-1)
     *
     * @return array{string, string} content and revision format
     */
    private function body(WikiJsonExportDocument $document, WikiJsonLinkMap $links): array
    {
        $markdown = $this->writer->write($document->data, $links);

        return Configuration::storesMarkdown($this->editorType)
            ? [$markdown, WikiPageRevision::FORMAT_MARKDOWN]
            : [$this->markdownConverter->markdownToHtml($markdown), WikiPageRevision::FORMAT_HTML];
    }

    /**
     * Stores the files a page points at; each one refused, missing or over a limit is skipped, reported once per page
     * and reason. A file already stored by this import (for an earlier page) is linked, not stored again (audit
     * ZKU-L-2).
     *
     * @param list<string> $ids export attachment ids
     *
     * @return array<string, string> export attachment id => URL of the stored attachment
     */
    private function storeAttachments(WikiSpace $space, WikiPage $page, array $ids, WikiJsonImportAttachments $stored, WikiJsonExport $export, string $directory, object $author, WikiImportReport $report): array
    {
        if ($ids === []) {
            return [];
        }
        if (!$this->attachmentsEnabled || !$this->attachmentService instanceof WikiAttachmentService || !$this->urls->canLinkAttachments()) {
            $report->attachmentsSkipped += count($ids);
            $report->addMessage(sprintf('%s: %d attachment(s) skipped: attachments are not enabled.', $page->getSlug(), count($ids)));

            return [];
        }

        $already  = null;
        $urls     = [];
        $missing  = 0;
        $overPage = 0;
        $forPage  = 0;
        foreach ($ids as $id) {
            if (isset($stored->stored[$id])) {
                $urls[$id] = $stored->stored[$id];

                continue;
            }
            $attachment = $export->attachments[$id] ?? null;
            $path       = $attachment instanceof WikiJsonExportAttachment ? $this->reader->resolveFile($directory, $attachment->key) : null;
            if (!$attachment instanceof WikiJsonExportAttachment || $path === null) {
                ++$missing;

                continue;
            }
            if (!$this->withinLimits($stored, $forPage, $overPage, $report)) {
                continue;
            }

            $name = WikiAttachmentService::sanitizeName($attachment->name);

            try {
                $already ??= $this->attachmentRepository?->findByPage($page) ?? [];
                $file = $this->alreadyStored($already, $path, $name) ?? $this->attachmentService->upload($page, $path, $attachment->name, $author);
            } catch (WikiAttachmentRejectedException $exception) {
                ++$report->attachmentsSkipped;
                $report->addMessage(sprintf('%s: attachment "%s" refused (%s).', $page->getSlug(), $name, $exception->reason));

                continue;
            } catch (TransientStorageFailure $failure) {
                throw $failure;
            } catch (RuntimeException) {
                ++$report->attachmentsSkipped;
                $report->addMessage(sprintf('%s: attachment "%s" could not be stored.', $page->getSlug(), $name));

                continue;
            }

            ++$forPage;
            ++$stored->count;
            $url = $this->urls->attachmentUrl($space, $file->getId());
            if ($url === null) {
                // @codeCoverageIgnoreStart
                ++$report->attachmentsSkipped;

                continue;
                // @codeCoverageIgnoreEnd
            }
            ++$report->attachmentsImported;
            $urls[$id] = $stored->stored[$id] = $url;
        }
        $this->reportSkipped($page->getSlug(), $missing, $overPage, $stored, $report);

        return $urls;
    }

    /**
     * Whether one more file may be stored, for this page and this import; counts it as skipped when not.
     */
    private function withinLimits(WikiJsonImportAttachments $stored, int $forPage, int &$overPage, WikiImportReport $report): bool
    {
        if ($stored->count >= $stored->maxPerImport) {
            ++$report->attachmentsSkipped;
            if (!$stored->limitReported) {
                $stored->limitReported = true;
                $report->addMessage(sprintf('The import stores at most %d attachments; the others are skipped.', $stored->maxPerImport));
            }

            return false;
        }
        if ($forPage >= $stored->maxPerPage) {
            ++$report->attachmentsSkipped;
            ++$overPage;

            return false;
        }

        return true;
    }

    /**
     * One message per page and reason for the attachments skipped as missing or over the per-page limit.
     */
    private function reportSkipped(string $slug, int $missing, int $overPage, WikiJsonImportAttachments $stored, WikiImportReport $report): void
    {
        if ($missing > 0) {
            $report->attachmentsSkipped += $missing;
            $report->addMessage(sprintf('%s: %d attachment(s) missing from the export, skipped.', $slug, $missing));
        }
        if ($overPage > 0) {
            $report->addMessage(sprintf('%s: %d attachment(s) skipped: a page gets at most %d.', $slug, $overPage, $stored->maxPerPage));
        }
    }

    /**
     * An attachment of the page with the same bytes and name (an update of a page imported before), else null.
     *
     * @param list<WikiAttachment> $already
     */
    private function alreadyStored(array $already, string $path, string $name): ?WikiAttachment
    {
        if ($already === []) {
            return null;
        }
        $hash = (string) hash_file('sha256', $path);
        foreach ($already as $attachment) {
            if ($attachment->getSha256() === $hash && $attachment->getOriginalName() === $name) {
                return $attachment;
            }
        }

        return null;
    }

    /**
     * The dry-run counterpart of {@see self::storeAttachments()}: same sharing and limits, nothing written.
     *
     * @param list<string> $ids
     */
    private function countDryRunAttachments(string $slug, array $ids, WikiJsonImportAttachments $stored, WikiJsonExport $export, string $directory, WikiImportReport $report): void
    {
        if (!$this->attachmentsEnabled) {
            $report->attachmentsSkipped += count($ids);

            return;
        }
        $missing  = 0;
        $overPage = 0;
        $forPage  = 0;
        foreach ($ids as $id) {
            if (isset($stored->stored[$id])) {
                continue;
            }
            $attachment = $export->attachments[$id] ?? null;
            if (!$attachment instanceof WikiJsonExportAttachment || $this->reader->resolveFile($directory, $attachment->key) === null) {
                ++$missing;

                continue;
            }
            if ($this->withinLimits($stored, $forPage, $overPage, $report)) {
                ++$forPage;
                ++$stored->count;
                ++$report->attachmentsImported;
                $stored->stored[$id] = '';
            }
        }
        $this->reportSkipped($slug, $missing, $overPage, $stored, $report);
    }

    /**
     * Parents before children, siblings in the order of the export.
     *
     * @return array{list<string>, array<string, string|null>} document ids in import order, and the parent of each
     */
    private function order(WikiJsonExport $export, WikiImportReport $report): array
    {
        $children = [];
        $roots    = [];
        $parents  = [];
        foreach ($export->documents as $id => $document) {
            $parentId = $document->parentId;
            if ($parentId !== null && $parentId !== $id && isset($export->documents[$parentId])) {
                $children[$parentId][] = $id;
                $parents[$id]          = $parentId;

                continue;
            }
            if ($parentId !== null) {
                $report->addMessage(sprintf('%s: its parent is not in the export; imported at the top level.', $document->title));
            }
            $roots[]      = $id;
            $parents[$id] = null;
        }

        $order   = [];
        $visited = [];
        $walk    = static function (string $root) use (&$order, &$visited, $children): void {
            $stack = [$root];
            while ($stack !== []) {
                $id = array_pop($stack);
                if (isset($visited[$id])) {
                    continue;
                }
                $visited[$id] = true;
                $order[]      = $id;
                foreach (array_reverse($children[$id] ?? []) as $child) {
                    $stack[] = $child;
                }
            }
        };

        foreach ($roots as $root) {
            $walk($root);
        }
        // What is left hangs from a parent cycle: the first document met becomes a root.
        foreach ($export->documents as $id => $document) {
            if (!isset($visited[$id])) {
                $report->addMessage(sprintf('%s: its parents form a cycle; imported at the top level.', $document->title));
                $parents[$id] = null;
                $walk($id);
            }
        }

        return [$order, $parents];
    }

    /**
     * A slug for each document, in import order: the title's, or the first free `-<n>` after it; a slug of an existing
     * readable page matches it. Documents with no slug available are left out.
     *
     * @param list<string> $order
     * @param array<string, WikiPage> $slugMap
     * @param array<string, true> $hiddenSlugs
     *
     * @return array<string, string> document id => slug
     */
    private function assignSlugs(WikiSpace $space, WikiJsonExport $export, array $order, array $slugMap, array $hiddenSlugs): array
    {
        $slugs   = [];
        $claimed = [];
        foreach ($order as $id) {
            $base = $this->slugBase($export->documents[$id]->title);
            // DJ-L1: the title's own slug held by a page the user may not read is refused, never worked around.
            if (isset($hiddenSlugs[$base])) {
                continue;
            }
            for ($n = 1; $n <= self::MAX_SLUG_SUFFIX; ++$n) {
                $slug = $n === 1 ? $base : $base . '-' . $n;
                if (isset($claimed[$slug]) || isset($hiddenSlugs[$slug])) {
                    continue;
                }
                if (isset($slugMap[$slug]) || $this->pageRepository->countBySpaceAndSlug($space, $slug) === 0) {
                    $claimed[$slug] = true;
                    $slugs[$id]     = $slug;

                    break;
                }
            }
        }

        return $slugs;
    }

    private function slugBase(string $title): string
    {
        try {
            $slug = $this->slugger->slugify($title);
        } catch (WikiInvalidSlugException) {
            return 'page';
        }

        return strlen($slug) > self::MAX_SLUG_BASE ? rtrim(substr($slug, 0, self::MAX_SLUG_BASE), '-') : $slug;
    }
}
