<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Markdown\WikiMarkdownLimitsInterface;
use Nowo\WikiBundle\Markdown\WikiMarkdownRendererInterface;
use Nowo\WikiBundle\Search\WikiPlainText;
use Nowo\WikiBundle\Service\WikiSearchService;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_filter;
use function array_values;
use function count;
use function max;
use function mb_strlen;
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
    /** Shortest query searched by default (`published_spaces.search_min_length`). */
    public const DEFAULT_MIN_LENGTH = 3;

    /** Rows of the text pass per hit asked for. */
    private const TEXT_ROWS_FACTOR = 4;

    public function __construct(
        private WikiPublishedPages $pages,
        private WikiSearchService $search,
        private WikiPublishedUrls $urls,
        private WikiPublishedLinkScrubber $scrubber,
        private ?WikiMarkdownRendererInterface $renderer = null,
        private int $minLength = self::DEFAULT_MIN_LENGTH,
    ) {
    }

    public function search(WikiPublishedScope $scope, string $query, int $limit = 10, ?string $spaceSlug = null): array
    {
        $query = trim($query);
        $limit = min(max($limit, 1), self::MAX_LIMIT);
        if ($query === '' || mb_strlen($query) < max(1, $this->minLength)) {
            return [];
        }
        if ($spaceSlug === null) {
            $spaces = array_values(array_filter($this->pages->spaces($scope), fn (WikiSpace $space): bool => $this->urls->spaceSegment($space) !== null));
        } else {
            $slug   = $this->urls->spaceSlug($scope, $spaceSlug);
            $space  = $slug === null ? null : $this->pages->space($scope, $slug);
            $spaces = $space instanceof WikiSpace && $this->urls->spaceSegment($space) === $spaceSlug ? [$space] : [];
        }
        if ($spaces === []) {
            return [];
        }

        $limits = $this->renderer instanceof WikiMarkdownLimitsInterface ? $this->renderer : null;
        $found  = [];
        // Audit ZEM-L1: about `$limit` rows per pass (titles: `$limit`; text: a few times more, as private URLs and
        // over-limit bodies drop candidates), never the whole budget for an anonymous request.
        foreach ([[true, $limit], [false, min($limit * self::TEXT_ROWS_FACTOR, WikiPublishedPages::MAX_ROWS)]] as [$titlesOnly, $rows]) {
            if (count($found) >= $limit) {
                break;
            }
            $candidates = $this->pages->matching($spaces, $query, $titlesOnly, $rows);
            // Audits ZEM-M1 / ZEM-v-L2: private wiki references in the texts neither match nor reach an excerpt; one
            // batch for the whole pass (the owner's spaces once, the referenced pages once).
            $texts = [];
            foreach ($candidates as $index => $row) {
                $texts[$index] = $row['contentText'] ?? WikiPlainText::fromHtml($row['contentHtml'] ?? '');
            }
            $texts = $this->scrubber->scrubTexts($scope, $texts);
            foreach ($candidates as $index => $row) {
                $page = $row[0];
                if (isset($found[$page->getId()]) || count($found) >= $limit) {
                    continue;
                }
                $hit = $this->search->plainTextHit($page, $row['contentHtml'], $texts[$index], $row['contentMarkdown'], $query, $limits);
                if ($hit === null) {
                    continue;
                }
                $found[$page->getId()] = new WikiPublishedArticle(
                    $page->getId(),
                    (string) $this->urls->spaceSegment($page->getSpace()),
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
