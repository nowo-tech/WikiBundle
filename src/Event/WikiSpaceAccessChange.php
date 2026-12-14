<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use function in_array;

/**
 * 2.7 (WK-CREATOR-ONLY): what a {@see WikiSpaceAccessChangedEvent} reports. New cases may be added in a minor: give a
 * `match` over it a default arm.
 */
enum WikiSpaceAccessChange: string
{
    /** The host added a grant (reported through `WikiSpaceAccessEventsInterface`). */
    case GrantAdded = 'grant_added';

    /** The host removed a grant. */
    case GrantRemoved = 'grant_removed';

    /** The host changed a grant (its level, for example). */
    case GrantChanged = 'grant_changed';

    /** The creator turned the creator-only mode on. */
    case CreatorOnlyEnabled = 'creator_only_enabled';

    /** The creator turned the creator-only mode off. */
    case CreatorOnlyDisabled = 'creator_only_disabled';

    /** The instance operator named another creator (`wiki:space:recover-owner`). */
    case OwnerRecovered = 'owner_recovered';

    /** The space was renamed (name and/or slug). */
    case Renamed = 'renamed';

    /** The space was archived. */
    case Archived = 'archived';

    /** The space was brought back from the archive. */
    case Unarchived = 'unarchived';

    /** The space was moved to the trash. */
    case Trashed = 'trashed';

    /** The space was restored from the trash. */
    case Restored = 'restored';

    /** The space was deleted for good (purged). */
    case Deleted = 'deleted';

    /** The space was published as a knowledge base. */
    case Published = 'published';

    /** The knowledge-base publication was taken back. */
    case Unpublished = 'unpublished';

    /** An archive was imported into the space. */
    case Imported = 'imported';

    /** The space was exported. */
    case Exported = 'exported';

    /**
     * Whether the change is a grant change, which only the host knows of and reports.
     */
    public function isGrantChange(): bool
    {
        return in_array($this, [self::GrantAdded, self::GrantRemoved, self::GrantChanged], true);
    }
}
