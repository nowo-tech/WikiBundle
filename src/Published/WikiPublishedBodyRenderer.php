<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\WikiBundle\Attachment\WikiAttachmentReferenceFilter;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Markdown\WikiMarkdownLimitsInterface;
use Nowo\WikiBundle\Markdown\WikiMarkdownRendererInterface;
use Nowo\WikiBundle\Markdown\WikiPublicMarkdownRendererInterface;
use Nowo\WikiBundle\Markdown\WikiRenderContext;
use Nowo\WikiBundle\Security\WikiHtmlSanitizerInterface;
use Nowo\WikiBundle\WikiBundle;
use Symfony\Contracts\Translation\TranslatorInterface;

use function htmlspecialchars;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * 2.3 (`published_spaces`): the body of a public page, for anyone. Never stored, never cached by the bundle.
 *
 * 1. Markdown is rendered by the renderer's public environment ({@see WikiPublicMarkdownRendererInterface}) inside a
 *    render frame of the page's space: `[[wiki:<uuid>]]` links resolve to public pages of the same owner only (else
 *    *Content not visible*), mentions stay as written (`@handle`, never a name or profile link), host directives and
 *    host file references are not resolved. A renderer without it renders the neutral cache's way. A source over the
 *    renderer's limits is never shown (its text could hold ids of hidden pages). HTML revisions use their stored HTML.
 * 2. The HTML is sanitized like the page body.
 * 3. Attachments are left out (deny by default): images of the bundle's attachments go, links to them lose their URL.
 * 4. Every reference into the private wiki, in any form, is replaced by the public URL of its page or by *Content not
 *    visible* (deny by default, {@see WikiPublishedLinkScrubber}).
 *
 * Stateless (worker mode).
 *
 * @internal
 */
final readonly class WikiPublishedBodyRenderer
{
    public function __construct(
        private WikiMarkdownRendererInterface $renderer,
        private WikiHtmlSanitizerInterface $sanitizer,
        private WikiRenderContext $renderContext,
        private ?WikiPublishedLinkScrubber $scrubber = null,
        private ?TranslatorInterface $translator = null,
    ) {
    }

    public function render(WikiPage $page, WikiPageRevision $revision): string
    {
        $space = $page->getSpace();
        if ($revision->isMarkdown()) {
            $markdown = $revision->getContentMarkdown() ?? '';
            $renderer = $this->renderer;
            if ($renderer instanceof WikiMarkdownLimitsInterface && $renderer->exceedsLimits($markdown)) {
                return '<p><em>' . htmlspecialchars($this->translator?->trans('wiki.published.too_large', [], WikiBundle::TRANSLATION_DOMAIN) ?? 'This content is too large to show here.', ENT_QUOTES | ENT_HTML5) . '</em></p>';
            }
            $html = $renderer instanceof WikiPublicMarkdownRendererInterface
                ? $this->renderContext->within($space, $page, static fn (): string => $renderer->renderForPublic($markdown))
                : $renderer->render($markdown);
        } else {
            $html = $revision->getContentHtml();
        }

        $html = WikiAttachmentReferenceFilter::withoutAttachments($this->sanitizer->sanitize($html));

        return $this->privateLinks($html, $space);
    }

    private function privateLinks(string $html, WikiSpace $space): string
    {
        return $this->scrubber instanceof WikiPublishedLinkScrubber ? $this->scrubber->scrubHtml($space, $html) : $html;
    }
}
