<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Support;

use Nowo\WikiBundle\QuickAccess\FavouriteAddResult;
use Nowo\WikiBundle\QuickAccess\WikiFavouriteStoreInterface;

use function array_search;
use function array_slice;
use function array_splice;
use function array_unshift;
use function count;
use function in_array;

/**
 * 2.18 (#601): a host favourite store for the tests (`favourites.store`): the page ids per person in the order the
 * host keeps them (the newest first), every call recorded. `$answer` forces the outcome of the next add().
 */
final class InMemoryFavouriteStore implements WikiFavouriteStoreInterface
{
    /** @var array<string, list<string>> person => page ids */
    public array $ids = [];

    /** @var list<array{0: string, 1: string, 2: string, 3?: int}> [call, user, page, limit] */
    public array $calls = [];

    public ?FavouriteAddResult $answer = null;

    public function add(string $userId, string $pageId, int $limit): FavouriteAddResult
    {
        $this->calls[] = ['add', $userId, $pageId, $limit];
        $ids           = $this->ids[$userId] ?? [];
        $answer        = $this->answer ?? (in_array($pageId, $ids, true) ? FavouriteAddResult::AlreadyFavourite : (count($ids) >= $limit ? FavouriteAddResult::LimitReached : FavouriteAddResult::Added));
        $this->answer  = null;
        if ($answer === FavouriteAddResult::Added) {
            array_unshift($ids, $pageId);
            $this->ids[$userId] = $ids;
        }

        return $answer;
    }

    public function remove(string $userId, string $pageId): bool
    {
        $this->calls[] = ['remove', $userId, $pageId];
        $ids           = $this->ids[$userId] ?? [];
        $at            = array_search($pageId, $ids, true);
        if ($at === false) {
            return false;
        }
        array_splice($ids, $at, 1);
        $this->ids[$userId] = $ids;

        return true;
    }

    public function pageIdsOf(string $userId, int $limit): array
    {
        return array_slice($this->ids[$userId] ?? [], 0, $limit);
    }

    public function countOf(string $userId): int
    {
        return count($this->ids[$userId] ?? []);
    }
}
