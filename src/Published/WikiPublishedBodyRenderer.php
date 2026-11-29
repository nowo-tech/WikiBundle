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
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function html_entity_decode;
use function htmlspecialchars;
use function is_string;
use function parse_url;
use function preg_replace_callback;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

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
 * 4. A link into the private wiki (any route of the bundle's controllers, matched by the router) points at the public
 *    URL of the page or space when that is public; otherwise it loses the link and keeps only its own label.
 *
 * Stateless (worker mode).
 *
 * @internal
 */
final readonly class WikiPublishedBodyRenderer
{
    /** An anchor of sanitized HTML: `href` and inner HTML captured. */
    private const ANCHOR = '#<a\b[^>]*?\shref="([^"]*)"[^>]*>(.*?)</a>#s';

    /** Controller namespaces of the private wiki (pages and the REST API). */
    private const PRIVATE_CONTROLLERS = ['Nowo\\WikiBundle\\Controller\\', 'Nowo\\WikiBundle\\Api\\'];

    public function __construct(
        private WikiMarkdownRendererInterface $renderer,
        private WikiHtmlSanitizerInterface $sanitizer,
        private WikiRenderContext $renderContext,
        private WikiPublishedPages $pages,
        private WikiPublishedUrls $urls,
        private ?UrlMatcherInterface $matcher = null,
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
        if (!$this->matcher instanceof UrlMatcherInterface) {
            return $html;
        }

        return preg_replace_callback(self::ANCHOR, function (array $match) use ($space): string {
            $target = $this->privateTarget(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($target === null) {
                return $match[0];
            }
            $url = $this->publicUrl($space, $target);

            return $url === null ? $match[2] : '<a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_HTML5) . '">' . $match[2] . '</a>';
        }, $html) ?? $html;
    }

    /**
     * The private wiki route a link points to: [space slug or null, page slug or null], or null for any other link.
     *
     * @return array{0: string|null, 1: string|null}|null
     */
    private function privateTarget(string $href): ?array
    {
        if ($href === '' || str_starts_with($href, '#') || !$this->matcher instanceof UrlMatcherInterface) {
            return null;
        }
        $parts = parse_url($href);
        if ($parts === false || !isset($parts['path'])) {
            return null;
        }
        $context = $this->matcher->getContext();
        if (isset($parts['host']) && strtolower($parts['host']) !== strtolower($context->getHost())) {
            return null; // another site
        }
        if (isset($parts['scheme']) && !isset($parts['host'])) {
            return null; // mailto:, tel:, …
        }
        $path = $parts['path'];
        $base = $context->getBaseUrl();
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        if (!str_starts_with($path, '/')) {
            return null; // a relative path: never a link the wiki writes
        }
        try {
            $attributes = $this->matcher->match($path);
        } catch (RoutingException) {
            return null;
        }
        $controller = $attributes['_controller'] ?? null;
        if (!is_string($controller) || !$this->isPrivate($controller)) {
            return null;
        }
        $spaceSlug = $attributes['spaceSlug'] ?? null;
        $pageSlug  = $attributes['pageSlug'] ?? null;

        return [is_string($spaceSlug) ? $spaceSlug : null, is_string($pageSlug) ? $pageSlug : null];
    }

    private function isPrivate(string $controller): bool
    {
        foreach (self::PRIVATE_CONTROLLERS as $namespace) {
            if (str_starts_with($controller, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The public URL of a private link's page or space in the rendered page's owner, or null (any other wiki route).
     *
     * @param array{0: string|null, 1: string|null} $target
     */
    private function publicUrl(WikiSpace $space, array $target): ?string
    {
        [$spaceSlug, $pageSlug] = $target;
        $targetSpace            = $spaceSlug === null ? null : $this->pages->space(WikiPublishedUrls::scopeOf($space), $spaceSlug);
        if (!$targetSpace instanceof WikiSpace) {
            return null;
        }
        if ($pageSlug === null) {
            return $this->urls->spaceUrl($targetSpace);
        }
        $page = $this->pages->page($targetSpace, $pageSlug);

        return $page instanceof WikiPage ? $this->urls->pageUrl($page) : null;
    }
}
