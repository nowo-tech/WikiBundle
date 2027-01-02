<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\QuickAccess;

use Nowo\TransactionContract\TransientStorageFailure;

/**
 * 2.18 (#601): where the favourites of a person are kept. The default is {@see DoctrineWikiFavouriteStore} (the
 * `<table_prefix>_page_favourites` table); `nowo_wiki.favourites.store` names a host service instead (for example a
 * host that keeps every kind of bookmark in one table). With a host store the kit's table is not part of the schema,
 * and the person's erasure and export are the host's (its own personal-data flow).
 *
 * The kit calls the store with a person's stored id ({@see WikiViewerScope::idOf()}) and a wiki page id, and never
 * shows a stored page id on its own: every id the store returns is filtered again for the viewer
 * ({@see WikiQuickAccess::readablePages()}), and an id of a page that is gone or not readable is dropped silently.
 * Ids are compared exactly (`Alice` is not `alice`).
 *
 * Implementations are stateless services (worker mode: nothing kept between calls) and safe under concurrency: two
 * requests of the same person adding at once never leave more than `$limit` favourites, nor the same page twice. A lock
 * conflict surfaces as {@see TransientStorageFailure} (the toggle answers 409 + CONFLICT_001 / CONFLICT_002).
 */
interface WikiFavouriteStoreInterface
{
    /**
     * Adds the page to the person's favourites unless it already is one or the person already keeps `$limit` of them.
     *
     * @param string $userId the person's stored id
     * @param string $pageId the wiki page id
     * @param int $limit the most favourites the person may keep now: `favourites.max` plus the person's favourites the
     *                   kit cannot show them now (hidden rows, at most 1000), so only readable favourites count toward
     *                   `favourites.max` (audit VC-1)
     *
     * @throws TransientStorageFailure on a lock conflict
     */
    public function add(string $userId, string $pageId, int $limit): FavouriteAddResult;

    /**
     * Removes the page from the person's favourites.
     *
     * @throws TransientStorageFailure on a lock conflict
     *
     * @return bool whether a favourite was removed
     */
    public function remove(string $userId, string $pageId): bool;

    /**
     * The person's favourite page ids in the order the sidebar lists them (the kit's store: the newest first), at most
     * `$limit`.
     *
     * @return list<string>
     */
    public function pageIdsOf(string $userId, int $limit): array;

    /** How many favourites the person keeps, readable or not. */
    public function countOf(string $userId): int;
}
