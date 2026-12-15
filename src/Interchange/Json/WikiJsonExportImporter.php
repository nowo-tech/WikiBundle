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
 * - Attachments: each file a page points at is stored for that page through {@see WikiAttachmentService} (its size,
 *   type sniffing, quota and scanner; same access as the page) and the image or link points at it. Unreferenced files
 *   are ignored. A new page with attachments gets two revisions: the text, then the text with its attachments (an
 *   attachment needs its page first).
 *
 * Each page is written in its own transaction by the page and attachment services; nothing here clears or flushes an
 * entity manager. A page that fails is reported and the import goes on; a lock conflict
 * ({@see TransientStorageFailure}) ends it, and running it again resumes where it stopped (skipped pages). Stateless.
 */
final readonly class WikiJsonExportImporter
{
    /** Longest slug base taken from a title, so that a `-<n>` suffix still fits the 120-character column. */
    private const MAX_SLUG_BASE = 100;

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
    ): void {
        $export = $this->reader->read($directory);
        foreach ($export->failures as $failure) {
            ++$report->failed;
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
        $links = new WikiJsonLinkMap($pageUrls);

        /** @var array<string, WikiPage> $pages imported (or matched) page of each document */
        $pages = [];
        foreach ($order as $id) {
            $document = $export->documents[$id];

            try {
                $slug = $slugs[$id] ?? throw new WikiInterchangeException('No slug is available for this title.');
                $page = $this->importDocument($space, $document, $slug, $parents[$id], $pages, $slugMap, $links, $export, $directory, $author, $updateExisting, $dryRun, $report);
            } catch (InvalidArgumentException $exception) {
                ++$report->failed;
                $report->addMessage(sprintf('%s: %s', $document->title, $exception->getMessage()));

                continue;
            } catch (UniqueConstraintViolationException) {
                ++$report->failed;
                $report->addMessage(sprintf('%s: another write took its slug meanwhile; import it again.', $document->title));

                continue;
            }

            $pages[$id] = $page;
        }
    }

    /**
     * @param array<string, WikiPage> $pages
     * @param array<string, WikiPage> $slugMap
     *
     * @throws WikiInterchangeException when the parent failed or the converted body is too large
     * @throws UniqueConstraintViolationException when another create took the slug meanwhile (nothing written)
     */
    private function importDocument(
        WikiSpace $space,
        WikiJsonExportDocument $document,
        string $slug,
        ?string $parentId,
        array $pages,
        array &$slugMap,
        WikiJsonLinkMap $links,
        WikiJsonExport $export,
        string $directory,
        object $author,
        bool $updateExisting,
        bool $dryRun,
        WikiImportReport $report,
    ): WikiPage {
        $parent = null;
        if ($parentId !== null) {
            $parent = $pages[$parentId] ?? throw new WikiInterchangeException(sprintf('Parent document "%s" was not imported.', $export->documents[$parentId]->title));
        }

        $existing    = $slugMap[$slug] ?? null;
        $attachments = $this->writer->attachmentIds($document->data);
        if ($existing instanceof WikiPage && !$updateExisting) {
            ++$report->skipped;
            $report->addMessage(sprintf('Skipped existing page "%s".', $slug));

            return $existing;
        }

        if ($dryRun) {
            $this->body($document, $links);
            $existing instanceof WikiPage ? ++$report->updated : ++$report->created;
            $this->countDryRunAttachments($attachments, $export, $directory, $report);

            return $slugMap[$slug] = $existing ?? new WikiPage($space, $slug, $document->title, $parent);
        }

        if (!$existing instanceof WikiPage) {
            [$content, $format] = $this->body($document, $links);
            $page               = $this->pageService->create($space, $document->title, $content, $author, $parent, $slug, $format);
            $slugMap[$slug]     = $page;
            ++$report->created;

            try {
                $stored = $this->storeAttachments($space, $page, $attachments, $export, $directory, $author, $report);
                if ($stored !== []) {
                    [$content, $format] = $this->body($document, $links->withAttachments($stored));
                    $this->pageService->saveRevision($page, $document->title, $content, $author, $format);
                }
            } catch (InvalidArgumentException $exception) {
                // The page is imported (committed); only the revision that links its attachments is missing.
                $report->addMessage(sprintf('%s: imported without its attachments (%s).', $slug, $exception->getMessage()));
            }

            return $page;
        }

        $stored             = $this->storeAttachments($space, $existing, $attachments, $export, $directory, $author, $report);
        [$content, $format] = $this->body($document, $links->withAttachments($stored));
        $this->pageService->saveRevision($existing, $document->title, $content, $author, $format);
        ++$report->updated;

        return $existing;
    }

    /**
     * The stored body of a document: Markdown for Markdown editors, HTML for the others.
     *
     * @throws WikiInterchangeException when the converted Markdown is over the document limit
     *
     * @return array{string, string} content and revision format
     */
    private function body(WikiJsonExportDocument $document, WikiJsonLinkMap $links): array
    {
        $markdown = $this->writer->write($document->data, $links);
        if (strlen($markdown) > $this->maxDocumentBytes) {
            throw new WikiInterchangeException(sprintf('The document exceeds the limit of %d bytes once converted.', $this->maxDocumentBytes));
        }

        return Configuration::storesMarkdown($this->editorType)
            ? [$markdown, WikiPageRevision::FORMAT_MARKDOWN]
            : [$this->markdownConverter->markdownToHtml($markdown), WikiPageRevision::FORMAT_HTML];
    }

    /**
     * Stores the files a page points at; each one refused or missing is skipped with a message.
     *
     * @param list<string> $ids export attachment ids
     *
     * @return array<string, string> export attachment id => URL of the stored attachment
     */
    private function storeAttachments(WikiSpace $space, WikiPage $page, array $ids, WikiJsonExport $export, string $directory, object $author, WikiImportReport $report): array
    {
        if ($ids === []) {
            return [];
        }
        if (!$this->attachmentsEnabled || !$this->attachmentService instanceof WikiAttachmentService || !$this->urls->canLinkAttachments()) {
            $report->attachmentsSkipped += count($ids);
            $report->addMessage(sprintf('%s: %d attachment(s) skipped: attachments are not enabled.', $page->getSlug(), count($ids)));

            return [];
        }

        $already = $this->attachmentRepository?->findByPage($page) ?? [];
        $stored  = [];
        foreach ($ids as $id) {
            $attachment = $export->attachments[$id] ?? null;
            $path       = $attachment instanceof WikiJsonExportAttachment ? $this->reader->resolveFile($directory, $attachment->key) : null;
            if (!$attachment instanceof WikiJsonExportAttachment || $path === null) {
                ++$report->attachmentsSkipped;
                $report->addMessage(sprintf('%s: an attachment is missing from the export, skipped.', $page->getSlug()));

                continue;
            }

            $name = WikiAttachmentService::sanitizeName($attachment->name);

            try {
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

            $url = $this->urls->attachmentUrl($space, $file->getId());
            if ($url === null) {
                // @codeCoverageIgnoreStart
                ++$report->attachmentsSkipped;

                continue;
                // @codeCoverageIgnoreEnd
            }
            ++$report->attachmentsImported;
            $stored[$id] = $url;
        }

        return $stored;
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
     * @param list<string> $ids
     */
    private function countDryRunAttachments(array $ids, WikiJsonExport $export, string $directory, WikiImportReport $report): void
    {
        foreach ($ids as $id) {
            $attachment = $export->attachments[$id] ?? null;
            if ($this->attachmentsEnabled && $attachment instanceof WikiJsonExportAttachment && $this->reader->resolveFile($directory, $attachment->key) !== null) {
                ++$report->attachmentsImported;
            } else {
                ++$report->attachmentsSkipped;
            }
        }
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
