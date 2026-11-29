<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Markdown\WikiMarkdownLimitsInterface;
use Nowo\WikiBundle\Markdown\WikiMarkdownRendererInterface;
use Nowo\WikiBundle\Service\WikiSearchService;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_values;
use function count;
use function max;
use function min;
use function trim;

/**
 * 2.3: {@see WikiPublishedArticleSearchInterface} on {@see WikiPublishedPages}: the scope's public spaces (or one of
 * them), their public pages only, title matches first, then title or plain-text matches; the excerpt is the plain-text
 * one of the wiki search ({@see WikiSearchService::plainTextHit()}: never markup, never the source of a page over the
 * renderer's limits; links to hidden pages are not part of the plain text). No viewer, no author data. Stateless.
 */
final readonly class WikiPublishedArticleSearch implements WikiPublishedArticleSearchInterface
{
    public function __construct(
        private WikiPublishedPages $pages,
        private WikiSearchService $search,
        private WikiPublishedUrls $urls,
        private ?WikiMarkdownRendererInterface $renderer = null,
    ) {
    }

    public function search(WikiPublishedScope $scope, string $query, int $limit = 10, ?string $spaceSlug = null): array
    {
        $query = trim($query);
        $limit = min(max($limit, 1), self::MAX_LIMIT);
        if ($query === '') {
            return [];
        }
        if ($spaceSlug === null) {
            $spaces = $this->pages->spaces($scope);
        } else {
            $space  = $this->pages->space($scope, $spaceSlug);
            $spaces = $space instanceof WikiSpace ? [$space] : [];
        }
        if ($spaces === []) {
            return [];
        }

        $limits = $this->renderer instanceof WikiMarkdownLimitsInterface ? $this->renderer : null;
        $found  = [];
        foreach ([true, false] as $titlesOnly) {
            foreach ($this->pages->matching($spaces, $query, $titlesOnly, WikiPublishedPages::MAX_ROWS) as $row) {
                $page = $row[0];
                if (isset($found[$page->getId()]) || count($found) >= $limit) {
                    continue;
                }
                $hit = $this->search->plainTextHit($page, $row['contentHtml'], $row['contentText'], $row['contentMarkdown'], $query, $limits);
                if ($hit === null) {
                    continue;
                }
                $found[$page->getId()] = new WikiPublishedArticle(
                    $page->getId(),
                    $page->getSpace()->getSlug(),
                    $page->getSlug(),
                    $page->getTitle(),
                    $hit['excerpt'],
                    $page->getUpdatedAt(),
                    $this->urls->pageParameters($page),
                    $this->urls->pageUrl($page, UrlGeneratorInterface::ABSOLUTE_URL),
                );
            }
        }

        return array_values($found);
    }
}
