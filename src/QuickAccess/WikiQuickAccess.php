<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\QuickAccess;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\RetryableException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageFavourite;
use Nowo\WikiBundle\Entity\WikiPageVisit;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Interchange\Json\WikiImportUrls;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Security\WikiPageVisibility;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Throwable;

use function array_chunk;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function count;
use function in_array;
use function max;
use function min;

use const PHP_INT_MAX;

/**
 * 1.45: favourites (`favourites.enabled`) and recently viewed pages (`recents.enabled`) of the person viewing the wiki.
 *
 * Every list is built for one view ({@see WikiViewerScope}, computed once per view) before anything is cut to the shown
 * size: the person's own rows (exact id), only the spaces of the current tenant the viewer may read now (in the SQL),
 * only live pages (archived and trashed pages are left out by the query), then View on the page and every ancestor.
 * A page the viewer lost access to is never listed; its row is kept (it shows again if access comes back), never counts
 * toward `favourites.max` (audit VC-1) and can be removed by its id ({@see self::removeFavouriteById()}). Visits older
 * than `recents.retention_days` are never listed and are deleted on the next visit and by `wiki:recents:purge`.
 * Stateless (worker mode).
 */
final readonly class WikiQuickAccess
{
    /** Favourite rows read at most to count the readable ones against `favourites.max`. */
    public const MAX_FAVOURITE_SCAN = 1000;

    /** 2.18: hidden favourites (stored, not readable now) added at most to `favourites.max` for the store's limit. */
    public const MAX_HIDDEN = 1000;

    private WikiFavouriteStoreInterface $favouriteStore;

    /**
     * @param array{enabled: bool, max: int, shown: int} $favourites `favourites` options
     * @param array{enabled: bool, keep: int, shown: int, retention_days: int} $recents `recents` options
     * @param WikiFavouriteStoreInterface|null $favouriteStore 2.18: `favourites.store` (null: the kit's {@see DoctrineWikiFavouriteStore})
     * @param WikiReadableSpaces|null $readableSpaces 2.18: the viewer's spaces for {@see self::readablePages()} (null: it lists nothing)
     * @param WikiImportUrls|null $urls 2.18: the `page_view` URLs of the links (null: no link can be built)
     * @param bool $hostStore 2.18: `favourites.store` names a host service (the deprecated {@see self::favourites()} then lists nothing)
     */
    public function __construct(
        private WikiQuickAccessStore $store,
        private array $favourites,
        private array $recents,
        private ?LoggerInterface $logger = null,
        ?WikiFavouriteStoreInterface $favouriteStore = null,
        private ?WikiReadableSpaces $readableSpaces = null,
        private ?WikiImportUrls $urls = null,
        private bool $hostStore = false,
    ) {
        $this->favouriteStore = $favouriteStore ?? $store->favouriteStore();
    }

    public function favouritesEnabled(): bool
    {
        return $this->favourites['enabled'];
    }

    public function recentsEnabled(): bool
    {
        return $this->recents['enabled'];
    }

    /**
     * 2.18 (#601): the viewer's favourites they may still read in this view's tenant, in the store's order (the kit's
     * store: the newest first), at most `favourites.shown`: the sidebar's Favourites section.
     *
     * @return list<WikiReadablePageLink>
     */
    public function favouriteLinks(WikiViewerScope $scope): array
    {
        $userId = $scope->userId();
        if (!$this->favourites['enabled'] || $userId === null) {
            return [];
        }

        return $this->links($scope, $this->favouriteStore->pageIdsOf($userId, self::MAX_FAVOURITE_SCAN), $this->favourites['shown']);
    }

    /**
     * 2.18 (#601): the pages of `$pageIds` the user may read now, in the order given, each once; an id that is unknown,
     * gone or not readable is dropped silently (the answer says nothing about it). For a host that keeps page ids of its
     * own (a favourites or bookmarks table, `favourites.store`) and shows them as wiki links.
     *
     * The page view's read rule: the role gate ({@see WikiAccessCheckerInterface::canList()}); the page's space among
     * the spaces of the tenant / team resolver with {@see WikiAction::View} on it, not archived and not in the trash;
     * {@see WikiAction::View} on the page and on every ancestor ({@see WikiPageVisibility}); the page not archived and
     * not in the trash. Not bounded to one tenant (the sidebar's {@see self::favouriteLinks()} is).
     *
     * The space checker ({@see WikiSpaceAccessCheckerInterface}) is called once per listed space and once per page and
     * ancestor walked (a decision is reused within the call only: a checker that is expensive per call should memoise
     * per request, for example behind a `ResetInterface`). Queries: per chunk of 500 ids, one for pages that are all
     * roots, else one more per ancestor level ({@see WikiQuickAccessStore::readablePageCandidates()}), plus what the
     * resolver and the checker read. Nothing is kept between calls (worker mode).
     *
     * @param object $user the viewer (a {@see UserInterface}; anything else reads nothing)
     * @param list<string> $pageIds wiki page ids
     *
     * @return list<WikiReadablePageLink>
     */
    public function readablePages(object $user, array $pageIds): array
    {
        if (!$user instanceof UserInterface || !$this->readableSpaces instanceof WikiReadableSpaces || $pageIds === []) {
            return [];
        }

        return $this->links($this->readableSpaces->forUser($user), $pageIds, PHP_INT_MAX);
    }

    /**
     * The viewer's favourites they may still read in this view's tenant, the newest first, at most `favourites.shown`.
     *
     * @deprecated since 2.18: use {@see self::favouriteLinks()}; with a host store (`favourites.store`) this lists nothing
     *
     * @return list<WikiPageFavourite>
     */
    public function favourites(WikiViewerScope $scope): array
    {
        $userId = $scope->userId();
        if (!$this->favourites['enabled'] || $userId === null || $this->hostStore) {
            return [];
        }

        /** @var list<WikiPageFavourite> $rows */
        $rows = $this->readable($scope, $this->store->favourites($userId, $scope->spaceIds(), self::MAX_FAVOURITE_SCAN), $this->favourites['shown']);

        return $rows;
    }

    /**
     * The pages the viewer opened last and may still read in this view's tenant, the last first, without `$current`,
     * at most `recents.shown`.
     *
     * @return list<WikiPageVisit>
     */
    public function recents(WikiViewerScope $scope, ?WikiPage $current = null, ?DateTimeImmutable $now = null): array
    {
        $userId = $scope->userId();
        if (!$this->recents['enabled'] || $userId === null) {
            return [];
        }
        $since = ($now ?? new DateTimeImmutable())->modify('-' . $this->recents['retention_days'] . ' days');

        /** @var list<WikiPageVisit> $rows */
        $rows = $this->readable($scope, $this->store->visits($userId, $scope->spaceIds(), $this->recents['keep'], $since), $this->recents['shown'], $current);

        return $rows;
    }

    /** Whether the page is one of the viewer's favourites (false when favourites are off). */
    public function isFavourite(UserInterface $viewer, WikiPage $page): bool
    {
        $userId = WikiViewerScope::idOf($viewer);

        return $this->favourites['enabled'] && $userId !== null && in_array($page->getId(), $this->favouriteStore->pageIdsOf($userId, $this->favourites['max'] + self::MAX_FAVOURITE_SCAN), true);
    }

    /** Whether the viewer can keep favourites at all (favourites on, a user with a valid id). */
    public function canKeepFavourites(UserInterface $viewer): bool
    {
        return $this->favourites['enabled'] && WikiViewerScope::idOf($viewer) !== null;
    }

    /**
     * Adds the page to, or removes it from, the viewer's favourites, through the favourite store. The caller has checked
     * that the viewer may read the page. Only the favourites the viewer can still read in this tenant count toward
     * `favourites.max` (audit VC-1): the store is given `favourites.max` plus the viewer's hidden favourites (stored,
     * not readable now; at most {@see self::MAX_HIDDEN}) as its limit, so hidden ones never block an add, and the
     * refusal says nothing about them. Lock conflicts propagate (the route answers 409 + CONFLICT_001 / CONFLICT_002).
     */
    public function setFavourite(WikiViewerScope $scope, WikiPage $page, bool $favourite): WikiFavouriteResult
    {
        $userId = $scope->userId();
        if (!$this->favourites['enabled'] || $userId === null) {
            return WikiFavouriteResult::Unchanged;
        }
        if (!$favourite) {
            // @igor-ignore - a write to the database through a stateless service (rows, not service state); nothing is kept between requests.
            return $this->favouriteStore->remove($userId, $page->getId()) ? WikiFavouriteResult::Removed : WikiFavouriteResult::Unchanged;
        }
        $ids = $this->favouriteStore->pageIdsOf($userId, self::MAX_FAVOURITE_SCAN);
        if (in_array($page->getId(), $ids, true)) {
            return WikiFavouriteResult::Unchanged;
        }
        $readable = count($this->readableIn($scope, $ids, PHP_INT_MAX));
        $hidden   = min(self::MAX_HIDDEN, max(0, $this->favouriteStore->countOf($userId) - $readable));

        // @igor-ignore - a write to the database through a stateless service (rows, not service state); nothing is kept between requests.
        return $this->favouriteStore->add($userId, $page->getId(), $this->favourites['max'] + $hidden)->toResult();
    }

    /**
     * Removes one of the viewer's favourites, whatever its page (gone, archived, trashed, moved under a hidden page or in
     * another tenant: audit VC-1). 2.18: `$id` is the page id (the sidebar's remove item); the kit's store also takes the
     * favourite's 2.17 row id, for one minor. The same outcome whether the favourite existed, belonged to someone else
     * or never existed, so the call reveals nothing.
     */
    public function removeFavouriteById(UserInterface $viewer, string $id): void
    {
        $userId = WikiViewerScope::idOf($viewer);
        if (!$this->favourites['enabled'] || $userId === null) {
            return;
        }
        // @igor-ignore - a write to the database through a stateless service (rows, not service state); nothing is kept between requests.
        if (!$this->favouriteStore->remove($userId, $id) && $this->favouriteStore instanceof DoctrineWikiFavouriteStore) {
            // @igor-ignore - a write to the database through a stateless service (rows, not service state); nothing is kept between requests.
            $this->favouriteStore->removeByRowId($userId, $id);
        }
    }

    /**
     * Records that the viewer opened the page (recents on). Best effort, never a 500 (audit VC-2): the page view is a
     * read, so any failure of this bookkeeping is logged and the page is shown anyway (the visit is recorded on the next
     * one), except a lock conflict inside a transaction the caller had open: it may have rolled back the caller's work
     * too, so it propagates.
     */
    public function recordVisit(UserInterface $viewer, WikiPage $page): void
    {
        $userId = WikiViewerScope::idOf($viewer);
        if (!$this->recents['enabled'] || $userId === null) {
            return;
        }

        $nested = $this->store->inTransaction();
        try {
            // @igor-ignore - a write to the database through a stateless service (rows, not service state); nothing is kept between requests.
            $this->store->recordVisit($page, $userId, $this->recents['keep'], $this->recents['retention_days']);
        } catch (TransientStorageFailure|RetryableException $failure) {
            if ($nested) {
                throw $failure;
            }
            $this->logger?->warning('Wiki: a page visit was not recorded (lock conflict); the recents list catches up on the next visit.', ['bundle' => 'nowo_wiki', 'exception_class' => $failure::class]);
        } catch (Throwable $failure) {
            $this->logger?->error('Wiki: a page visit was not recorded.', ['bundle' => 'nowo_wiki', 'exception_class' => $failure::class]);
        }
    }

    /**
     * The readable pages of `$pageIds` in the scope as links, in the order given, each once, at most `$max`.
     *
     * @param list<string> $pageIds
     *
     * @return list<WikiReadablePageLink>
     */
    private function links(WikiViewerScope $scope, array $pageIds, int $max): array
    {
        $urls = $this->urls;
        if (!$urls instanceof WikiImportUrls) {
            return [];
        }
        $links = [];
        foreach ($this->readableIn($scope, $pageIds, $max) as $page) {
            $space = $page->getSpace();
            $url   = $urls->pageUrl($space, $page->getSlug());
            if ($url !== null) {
                $links[] = new WikiReadablePageLink($page->getId(), $page->getTitle(), $url, $space->getId(), $space->getName(), $page->getIcon());
            }
        }

        return $links;
    }

    /**
     * The pages of `$pageIds` the scope's viewer may read (the scope's spaces, live page, View on the page and every
     * ancestor), in the order given, each once, at most `$max`; read in chunks of {@see WikiQuickAccessStore::PAGE_CHUNK}.
     *
     * @param list<string> $pageIds
     *
     * @return list<WikiPage>
     */
    private function readableIn(WikiViewerScope $scope, array $pageIds, int $max): array
    {
        $spaceIds = $scope->spaceIds();
        $readable = [];
        foreach (array_chunk(array_keys(array_fill_keys($pageIds, true)), WikiQuickAccessStore::PAGE_CHUNK) as $chunk) {
            $chunk = array_map(strval(...), $chunk);
            $pages = $this->store->readablePageCandidates($chunk, $spaceIds);
            foreach ($chunk as $id) {
                $page = $pages[$id] ?? null;
                if ($page instanceof WikiPage && $scope->canRead($page)) {
                    $readable[] = $page;
                    if (count($readable) >= $max) {
                        return $readable;
                    }
                }
            }
        }

        return $readable;
    }

    /**
     * @param list<WikiPageFavourite|WikiPageVisit> $rows
     *
     * @return list<WikiPageFavourite|WikiPageVisit>
     */
    private function readable(WikiViewerScope $scope, array $rows, int $shown, ?WikiPage $current = null): array
    {
        $readable = [];
        foreach ($rows as $row) {
            if (count($readable) >= $shown) {
                break;
            }
            $page = $row->getPage();
            if (($current instanceof WikiPage && $page->getId() === $current->getId()) || !$scope->canRead($page)) {
                continue;
            }
            $readable[] = $row;
        }

        return $readable;
    }
}
