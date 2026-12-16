<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Markdown;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Preview\WikiPreviewMarks;

use function in_array;

/**
 * 1.24 (spec 218): one viewer render in progress — the space and page it renders, the reach it may not go beyond, and
 * the page links the resolver resolved for it (URL → page id). Lives only for the render ({@see WikiRenderContext}).
 */
final class WikiRenderFrame
{
    /** @var array<string, string> URL => page id */
    private array $pageLinks = [];

    /**
     * @param WikiRenderFileLinks|null $fileLinks 2.10.0: where the host files of this render point to (the client API);
     *                                            null: where the host's resolver says
     */
    public function __construct(
        public readonly WikiSpace $space,
        public readonly ?WikiPage $page = null,
        public readonly ?WikiRenderReach $reach = null,
        public readonly ?WikiRenderFileLinks $fileLinks = null,
    ) {
    }

    /** Whether the render may show something of the space (always, without a reach). */
    public function reaches(WikiSpace $space): bool
    {
        return !$this->reach instanceof WikiRenderReach || $this->reach->reachesSpace($space);
    }

    /** Records that a page link of this render was resolved to the URL. */
    public function recordPageLink(string $url, string $pageId): void
    {
        if ($url !== '') {
            // @igor-ignore - One frame per render, made and dropped by WikiRenderContext; never a shared service.
            $this->pageLinks[$url] = $pageId;
        }
    }

    /** 1.40: whether a page link of this render resolved to the page (the viewer may open it). */
    public function hasResolvedPage(string $pageId): bool
    {
        return in_array($pageId, $this->pageLinks, true);
    }

    /**
     * 2.12.0: every page link this render resolved (URL => page id): pages the viewer may open (the hover preview marks
     * them, {@see WikiPreviewMarks}).
     *
     * @return array<string, string>
     */
    public function pageLinks(): array
    {
        return $this->pageLinks;
    }

    /** The page a resolved link URL of this render points to, or null. */
    public function pageIdOfLink(string $url): ?string
    {
        return $this->pageLinks[$url] ?? null;
    }
}
