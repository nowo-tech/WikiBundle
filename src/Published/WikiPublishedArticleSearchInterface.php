<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

/**
 * 2.3 (`published_spaces`): search over **public** pages only — marked published, in a published space of the scope's
 * owner, not archived (trashed pages are archived), with a current revision. Matches the title or the plain text of the
 * current revision (literally, case-insensitive). No viewer is involved: the answer is the same for anyone.
 *
 * Built for a suggester port of the host (insert a public link in a reply). Stateless.
 *
 * A query shorter than `published_spaces.search_min_length` (3 by default) gives no hit. Private wiki URLs written in a
 * page's text neither match nor reach the excerpt. Rows are read through the wiki's own (private) entity manager with a
 * refresh hint, so calling it inside a host request never touches the host's managed objects or unflushed changes.
 */
interface WikiPublishedArticleSearchInterface
{
    /** Hits returned at most, whatever `$limit` says. */
    public const MAX_LIMIT = 50;

    /**
     * @param WikiPublishedScope $scope the owner whose published spaces are searched
     * @param string $query the text (trimmed; empty gives no hit)
     * @param int $limit hits at most (1 to {@see self::MAX_LIMIT})
     * @param string|null $spaceSlug only this published space of the owner, by its public segment (null: all of them)
     *
     * @return list<WikiPublishedArticle> title matches first, then text matches
     */
    public function search(WikiPublishedScope $scope, string $query, int $limit = 10, ?string $spaceSlug = null): array;
}
