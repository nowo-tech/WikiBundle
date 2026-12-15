<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Dto;

use function count;

/**
 * Summary of a wiki import run.
 */
final class WikiImportReport
{
    /** 2.11.0 (audit ZKU-L-3): most messages kept; the others are only counted ({@see self::$omittedMessages}). */
    public const MAX_MESSAGES = 100;

    /** @var list<string> */
    public array $messages = [];

    /** 2.11.0 (audit ZKU-L-3): messages left out once {@see self::MAX_MESSAGES} were kept. */
    public int $omittedMessages = 0;

    /**
     * Creates an import report with initial counters.
     *
     * @param int $created number of pages created
     * @param int $updated number of existing pages that received a new revision
     * @param int $skipped number of documents skipped
     * @param int $failed number of documents that failed to import
     * @param int $attachmentsImported 2.11.0: attachments of a JSON outline export stored (or, dry run, that would be)
     *                                 and linked from their page
     * @param int $attachmentsSkipped 2.11.0: attachments a page points at that were not stored (missing from the
     *                                export, refused by the attachment limits or scanner, attachments off)
     */
    public function __construct(
        public int $created = 0,
        public int $updated = 0,
        public int $skipped = 0,
        public int $failed = 0,
        public int $attachmentsImported = 0,
        public int $attachmentsSkipped = 0,
    ) {
    }

    /**
     * Appends a per-document message to the report; past {@see self::MAX_MESSAGES} it is only counted, so a crafted
     * archive cannot fill the session with flash messages (2.11.0, audit ZKU-L-3).
     *
     * @param string $message human-readable message to record
     */
    public function addMessage(string $message): void
    {
        if (count($this->messages) >= self::MAX_MESSAGES) {
            // @igor-ignore - Not shared worker service state.
            ++$this->omittedMessages;

            return;
        }
        // @igor-ignore - Not shared worker service state.
        $this->messages[] = $message;
    }
}
