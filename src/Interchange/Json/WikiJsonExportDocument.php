<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

/**
 * 2.11.0: one document of a JSON outline export, as read by {@see WikiJsonExportReader}.
 */
final readonly class WikiJsonExportDocument
{
    /**
     * @param string $id document id of the export
     * @param string|null $urlId short id that internal links (`/doc/<slug>-<urlId>`) carry, if any
     * @param string $title document title (never empty: "Untitled" when the export has none)
     * @param array<mixed> $data ProseMirror document (`{type: doc, content: [...]}`); empty when the export has none
     * @param string|null $parentId id of the parent document, null for a root
     * @param string $source name of the JSON file the document comes from
     */
    public function __construct(
        public string $id,
        public ?string $urlId,
        public string $title,
        public array $data,
        public ?string $parentId,
        public string $source,
    ) {
    }
}
