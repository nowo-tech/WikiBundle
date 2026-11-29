<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Markdown;

/**
 * 2.3 (`published_spaces`): a renderer that can render a page for **anyone** — page links resolve only to public pages
 * (through the public page resolver, inside a {@see WikiRenderContext} frame of the page's space), mentions are never
 * resolved to a person, host leaf directives and host file references are never resolved. Never stored.
 */
interface WikiPublicMarkdownRendererInterface
{
    /**
     * @param string $markdown the stored source
     *
     * @return string unsanitized HTML (the caller sanitizes it)
     */
    public function renderForPublic(string $markdown): string;
}
