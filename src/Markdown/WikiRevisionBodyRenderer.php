<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Markdown;

use Nowo\WikiBundle\Attachment\WikiAttachmentReferenceFilter;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Markdown\Milkdown\WikiFilePreviewFrames;
use Nowo\WikiBundle\Security\WikiHtmlSanitizerInterface;

/**
 * The body of a revision as the current viewer reads it (1.13, page view).
 *
 * An HTML revision, or any revision when the Markdown renderer is viewer-neutral, shows its stored `content_html`. A
 * Markdown revision rendered by a {@see WikiViewerMarkdownRendererInterface} (the Milkdown bridge) is rendered again
 * for the viewer — page links with the titles of pages they may read, mentions, host blocks — then sanitized and
 * stripped of attachment URLs of other spaces exactly like the stored cache. The result is never stored.
 *
 * 2.13.0: the render asks for embed frames ({@see WikiFilePreviewFrames::withEmbedFrames()}): an accepted `::embed` is a
 * sandboxed frame once `nowo_wiki_safe_html` has put it back; the page view is the only place that does.
 */
final readonly class WikiRevisionBodyRenderer
{
    /**
     * @param WikiMarkdownRendererInterface $renderer the Markdown renderer of the bundle
     * @param WikiHtmlSanitizerInterface $sanitizer sanitizes the rendered HTML
     * @param WikiAttachmentReferenceFilter|null $attachmentFilter drops attachment URLs of other spaces
     * @param WikiRenderContext|null $renderContext 1.24: the render runs inside a frame naming the revision's space and
     *                                              page, for the bundle's and the host's resolvers
     * @param WikiFilePreviewFrames|null $frames 2.13.0: the request's frames (embeds frame only inside this render)
     */
    public function __construct(
        private WikiMarkdownRendererInterface $renderer,
        private WikiHtmlSanitizerInterface $sanitizer,
        private ?WikiAttachmentReferenceFilter $attachmentFilter = null,
        private ?WikiRenderContext $renderContext = null,
        private ?WikiFilePreviewFrames $frames = null,
    ) {
    }

    /**
     * Returns the HTML body of the revision for the current viewer.
     *
     * @param WikiPageRevision $revision revision to show
     *
     * @return string sanitized HTML
     */
    public function body(WikiPageRevision $revision): string
    {
        return $this->bodyWithLinks($revision)['html'];
    }

    /**
     * 2.12.0: the body of {@see self::body()} and the page links its render resolved for the viewer (URL => page id;
     * empty for a stored body), which the hover preview marks.
     *
     * @return array{html: string, links: array<string, string>}
     */
    public function bodyWithLinks(WikiPageRevision $revision): array
    {
        $markdown = $revision->getContentMarkdown();
        if ($markdown === null || !$this->renderer instanceof WikiViewerMarkdownRendererInterface) {
            return ['html' => $revision->getContentHtml(), 'links' => []];
        }

        $renderer = $this->renderer;
        $page     = $revision->getPage();
        $frames   = $this->frames;
        $render   = $frames instanceof WikiFilePreviewFrames
            ? static fn (): string => $frames->withEmbedFrames(static fn (): string => $renderer->renderForViewer($markdown))
            : static fn (): string => $renderer->renderForViewer($markdown);
        [$html, $links] = $this->renderContext instanceof WikiRenderContext
            ? $this->renderContext->within($page->getSpace(), $page, static fn (WikiRenderFrame $frame): array => [$render(), $frame->pageLinks()])
            : [$render(), []];
        $html = $this->sanitizer->sanitize($html);

        return [
            'html'  => $this->attachmentFilter instanceof WikiAttachmentReferenceFilter ? $this->attachmentFilter->filter($page->getSpace(), $html) : $html,
            'links' => $links,
        ];
    }

    /**
     * Whether page bodies carry rich content (Mermaid, math) the dialect's read-side script draws.
     */
    public function hasRichContent(): bool
    {
        return $this->renderer instanceof WikiViewerMarkdownRendererInterface;
    }
}
