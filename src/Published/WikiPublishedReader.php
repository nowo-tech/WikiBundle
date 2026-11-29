<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use DateTimeImmutable;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;

use function count;
use function hash;
use function implode;
use function substr;

/**
 * 2.3: {@see WikiPublishedReaderInterface} on {@see WikiPublishedPages} (the public rule in SQL) and the public body
 * renderer. No viewer, no access checker: what is public is the same for anyone. Stateless (worker mode).
 */
final readonly class WikiPublishedReader implements WikiPublishedReaderInterface
{
    public function __construct(
        private WikiPublishedPages $pages,
        private WikiPublishedBodyRenderer $body,
    ) {
    }

    public function spaces(WikiPublishedScope $scope): array
    {
        $spaces = [];
        foreach ($this->pages->spaces($scope) as $space) {
            $spaces[] = $this->publishedSpace($space);
        }

        return $spaces;
    }

    public function space(WikiPublishedScope $scope, string $spaceSlug): ?WikiPublishedSpaceIndex
    {
        $space = $this->pages->space($scope, $spaceSlug);
        if (!$space instanceof WikiSpace) {
            return null;
        }
        $pages     = $this->pages->pages($space);
        $public    = [];
        $summaries = [];
        foreach ($pages as $page) {
            $public[$page->getId()] = true;
        }
        foreach ($pages as $page) {
            $summaries[] = $this->summary($page, $public);
        }

        return new WikiPublishedSpaceIndex($this->publishedSpace($space), $summaries);
    }

    public function page(WikiPublishedScope $scope, string $spaceSlug, string $pageSlug): ?WikiPublishedPageView
    {
        $space    = $this->pages->space($scope, $spaceSlug);
        $page     = $space instanceof WikiSpace ? $this->pages->page($space, $pageSlug) : null;
        $revision = $page?->getCurrentRevision();
        if (!$space instanceof WikiSpace || !$page instanceof WikiPage || !$revision instanceof WikiPageRevision) {
            return null;
        }

        // The breadcrumb: public ancestors, root first; a hidden ancestor ends it (nothing above it is shown).
        $trail = [];
        $seen  = [$page->getId() => true];
        for ($node = $page->getParent(); $node instanceof WikiPage && !isset($seen[$node->getId()]); $node = $node->getParent()) {
            $seen[$node->getId()] = true;
            if (!WikiPublishedPages::isPublic($node) || $node->getSpace()->getId() !== $space->getId()) {
                break;
            }
            $trail[] = $node;
        }
        $breadcrumbs = [];
        for ($i = count($trail) - 1; $i >= 0; --$i) {
            $ancestor      = $trail[$i];
            $parent        = $i + 1 < count($trail) ? $trail[$i + 1] : null;
            $breadcrumbs[] = $this->summary($ancestor, $parent instanceof WikiPage ? [$parent->getId() => true] : []);
        }
        $parent  = $trail[0] ?? null;
        $summary = $this->summary($page, $parent instanceof WikiPage ? [$parent->getId() => true] : []);
        $html    = $this->body->render($page, $revision);
        $etag    = '"' . substr(hash('sha256', implode("\n", [
            $page->getId(),
            $revision->getId(),
            $page->getTitle(),
            (string) $page->getIcon(),
            $page->getUpdatedAt()->format(DateTimeImmutable::ATOM),
            (string) $page->getPublishVersion(),
            $space->getName(),
            (string) $space->getVersion(),
            (string) $parent?->getSlug(),
            $html,
        ])), 0, 32) . '"';

        return new WikiPublishedPageView($this->publishedSpace($space), $summary, $html, $breadcrumbs, $etag);
    }

    private function publishedSpace(WikiSpace $space): WikiPublishedSpace
    {
        return new WikiPublishedSpace($space->getSlug(), $space->getName(), $space->getIcon(), $space->getPublishedAt() ?? $space->getUpdatedAt());
    }

    /**
     * @param array<string, true> $public ids of the public pages (the parent slug is shown only for one of them)
     */
    private function summary(WikiPage $page, array $public): WikiPublishedPageSummary
    {
        $parent = $page->getParent();

        return new WikiPublishedPageSummary(
            $page->getSlug(),
            $page->getTitle(),
            $page->getIcon(),
            $parent instanceof WikiPage && isset($public[$parent->getId()]) ? $parent->getSlug() : null,
            $page->getPosition(),
            $page->getUpdatedAt(),
        );
    }
}
