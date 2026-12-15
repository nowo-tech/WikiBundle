<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

/**
 * 2.11.0 (audit ZKU-L-2): the attachments of one JSON import — each export attachment is stored once, for the first
 * page that points at it, and the other pages link to that copy; the files stored are capped per import and per page.
 * One instance per import (never a service).
 */
final class WikiJsonImportAttachments
{
    /** @var array<string, string> export attachment id => URL of its stored copy (or a placeholder in a dry run) */
    public array $stored = [];

    /** Files stored so far by this import. */
    public int $count = 0;

    /** Whether the per-import limit was already reported. */
    public bool $limitReported = false;

    /**
     * @param int $maxPerImport most files one import stores
     * @param int $maxPerPage most files stored for one page
     */
    public function __construct(
        public readonly int $maxPerImport,
        public readonly int $maxPerPage,
    ) {
    }
}
