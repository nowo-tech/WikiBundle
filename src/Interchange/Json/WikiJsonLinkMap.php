<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

use const PHP_INT_MAX;

/**
 * 2.11.0: where the links of one imported document go — the wiki URL of each imported document (by the short id its
 * internal links carry) and of each attachment stored for this page (by the attachment id of the export). A link or
 * image the map does not resolve is written as its text only. It also carries the size limit of the written Markdown.
 */
final readonly class WikiJsonLinkMap
{
    /**
     * @param array<string, string> $pages urlId => page URL
     * @param array<string, string> $attachments export attachment id => attachment URL
     * @param int $maxBytes 2.11.0 (audit ZKU-L-1): the most bytes the written Markdown may take; the writer stops past it
     * @param WikiMarkdownBudget|null $budget bytes held by the document being written (set by the writer)
     */
    public function __construct(
        public array $pages = [],
        public array $attachments = [],
        public int $maxBytes = PHP_INT_MAX,
        public ?WikiMarkdownBudget $budget = null,
    ) {
    }

    /**
     * The same links with a fresh {@see WikiMarkdownBudget} of {@see self::$maxBytes}, for one document being written.
     */
    public function withBudget(): self
    {
        return new self($this->pages, $this->attachments, $this->maxBytes, new WikiMarkdownBudget($this->maxBytes));
    }

    /**
     * The same page links with the given attachment URLs.
     *
     * @param array<string, string> $attachments export attachment id => attachment URL
     */
    public function withAttachments(array $attachments): self
    {
        return new self($this->pages, $attachments, $this->maxBytes);
    }
}
