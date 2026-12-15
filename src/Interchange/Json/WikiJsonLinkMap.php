<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

/**
 * 2.11.0: where the links of one imported document go — the wiki URL of each imported document (by the short id its
 * internal links carry) and of each attachment stored for this page (by the attachment id of the export). A link or
 * image the map does not resolve is written as its text only.
 */
final readonly class WikiJsonLinkMap
{
    /**
     * @param array<string, string> $pages urlId => page URL
     * @param array<string, string> $attachments export attachment id => attachment URL
     */
    public function __construct(
        public array $pages = [],
        public array $attachments = [],
    ) {
    }

    /**
     * The same page links with the given attachment URLs.
     *
     * @param array<string, string> $attachments export attachment id => attachment URL
     */
    public function withAttachments(array $attachments): self
    {
        return new self($this->pages, $attachments);
    }
}
