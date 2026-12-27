<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

/**
 * 2.15 (Beacon spec 325): what attachFile() did with one file: `created` (stored), `unchanged` (already stored for that
 * external id) or `skipped` (its page is archived or in the trash).
 */
final readonly class WikiImportFileResult
{
    /**
     * @param string $externalId The file's id in the source
     * @param string $pageId The wiki page it is attached to
     * @param string|null $attachmentId The attachment (null when skipped)
     * @param string $outcome `created`, `unchanged` or `skipped`
     * @param string|null $url The attachment's download URL (path), to write into the page's Markdown; null when it
     *                         cannot be generated or the file was skipped
     */
    public function __construct(
        public string $externalId,
        public string $pageId,
        public ?string $attachmentId,
        public string $outcome,
        public ?string $url = null,
    ) {
    }
}
