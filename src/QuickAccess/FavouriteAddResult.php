<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\QuickAccess;

/**
 * 2.18 (#601): what {@see WikiFavouriteStoreInterface::add()} did. The kit maps it to {@see WikiFavouriteResult} (the
 * toggle's answers and JSON are unchanged): {@see self::AlreadyFavourite} is {@see WikiFavouriteResult::Unchanged}.
 */
enum FavouriteAddResult: string
{
    /** The page was added to the person's favourites. */
    case Added = 'added';

    /** The page already was one of the person's favourites (possibly added by a concurrent request). */
    case AlreadyFavourite = 'already_favourite';

    /** Refused: the person already keeps `$limit` favourites. */
    case LimitReached = 'limit_reached';

    /** The kit's toggle result for this outcome. */
    public function toResult(): WikiFavouriteResult
    {
        return match ($this) {
            self::Added            => WikiFavouriteResult::Added,
            self::AlreadyFavourite => WikiFavouriteResult::Unchanged,
            self::LimitReached     => WikiFavouriteResult::LimitReached,
        };
    }
}
