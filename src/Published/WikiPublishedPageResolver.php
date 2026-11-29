<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\MilkdownEditorBundle\Markdown\Resolver\PageResolverInterface;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\ResolvedPage;
use Nowo\WikiBundle\Markdown\WikiRenderContext;
use Nowo\WikiBundle\Markdown\WikiRenderFrame;

use function array_values;

/**
 * 2.3: the page resolver of the **public** Milkdown environment. Inside a {@see WikiRenderContext} frame (the public
 * page's space) a `[[wiki:<uuid>]]` link resolves only to a public page of a public space of the same owner — title and
 * public URL (no URL when the public routes are not loaded). Anything else is left out, so the renderer reads *Content
 * not visible*: no title, id or URL of the target. Outside a frame nothing resolves. No viewer, no state.
 *
 * @internal
 */
final readonly class WikiPublishedPageResolver implements PageResolverInterface
{
    public function __construct(
        private WikiPublishedPages $pages,
        private WikiPublishedUrls $urls,
        private WikiRenderContext $renderContext,
    ) {
    }

    public function resolvePages(array $ids): array
    {
        $frame = $this->renderContext->current();
        if ($ids === [] || !$frame instanceof WikiRenderFrame) {
            return [];
        }
        $resolved = [];
        foreach ($this->pages->pagesByIds(WikiPublishedUrls::scopeOf($frame->space), array_values($ids)) as $id => $page) {
            // Audit ZEM-v-L1: a page without a public URL (its space has no public segment, its owner no scope segment, or
            // the public routes are not loaded) is hidden: *Content not visible*, never its title.
            $url = $this->urls->pageUrl($page);
            if ($url === null) {
                continue;
            }
            $resolved[$id] = new ResolvedPage($page->getTitle(), $url);
            $frame->recordPageLink($url, $id);
        }

        return $resolved;
    }
}
