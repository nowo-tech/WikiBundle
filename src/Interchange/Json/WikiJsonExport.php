<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

/**
 * 2.11.0: what {@see WikiJsonExportReader} read from a JSON outline export: its documents in file order, its
 * attachments, and the entries it could not use (each one a failure of the import, with its message).
 */
final readonly class WikiJsonExport
{
    /**
     * @param array<string, WikiJsonExportDocument> $documents documents by id, in the order of the export
     * @param array<string, WikiJsonExportAttachment> $attachments attachments by id
     * @param list<string> $failures one message per document or collection file that could not be read
     */
    public function __construct(
        public array $documents,
        public array $attachments,
        public array $failures,
    ) {
    }
}
