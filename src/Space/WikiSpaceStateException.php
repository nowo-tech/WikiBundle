<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Space;

use RuntimeException;

/**
 * 1.50: the space is not in a state that allows the change: a purge of a space that is not archived (without `force`),
 * a rename of an archived space, or a rename or unarchive of a space being purged. Nothing was written. An API answers 409.
 */
final class WikiSpaceStateException extends RuntimeException
{
    /** A purge needs an archived space (or `force`). */
    public const NOT_ARCHIVED = 'not_archived';

    /** A purge started: the space only goes on to be deleted. */
    public const PURGING = 'purging';

    /** A rename (1.56: or an icon change) of an archived space (as the REST API refuses it): bring it back first. */
    public const ARCHIVED = 'archived';

    /** 2.4: the space is in the trash (an unarchive): restore it from the trash first. */
    public const TRASHED = 'trashed';

    /** 2.7: the space is creator-only (a publication): a creator-only space is never public. */
    public const CREATOR_ONLY = 'creator_only';

    /**
     * @param string $reason one of the constants (the code callers compare)
     * @param WikiSpaceLifecycleAction|null $action 1.56: the refused change, for the message only (the reason stays the
     *                                              same: `Icon` says "changing its icon", anything else "renaming it")
     */
    public function __construct(public readonly string $reason, public readonly ?WikiSpaceLifecycleAction $action = null)
    {
        parent::__construct(match ($reason) {
            self::NOT_ARCHIVED => 'Archive the space before purging it.',
            self::ARCHIVED     => match ($action) {
                WikiSpaceLifecycleAction::Icon        => 'Bring the space back before changing its icon.',
                WikiSpaceLifecycleAction::Publish     => 'Bring the space back before publishing it.',
                WikiSpaceLifecycleAction::PublishPage => 'Bring the space back before publishing its pages.',
                default                               => 'Bring the space back before renaming it.',
            },
            self::TRASHED      => 'Restore the space from the trash first.',
            self::CREATOR_ONLY => 'A creator-only space cannot be published.',
            default            => 'The space is being purged.',
        });
    }
}
