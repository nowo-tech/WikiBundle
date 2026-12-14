<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Space;

use Nowo\WikiBundle\Event\WikiSpaceAccessCheckEvent;

/**
 * 1.50: what {@see WikiSpaceLifecycleInterface} is asked to do to a space; the action of a
 * {@see WikiSpaceAccessCheckEvent}.
 */
enum WikiSpaceLifecycleAction: string
{
    /** Change the name and/or the slug. */
    case Rename = 'rename';

    /** Make the space read-only and hide it from navigation and search. */
    case Archive = 'archive';

    /** Bring an archived space back. */
    case Unarchive = 'unarchive';

    /** 1.56: set or clear the space icon. */
    case Icon = 'icon';

    /** Delete the space and everything in it, for good. */
    case Purge = 'purge';

    /** 2.3 (`published_spaces`): publish the space as a knowledge base. */
    case Publish = 'publish';

    /** 2.3 (`published_spaces`): take the space's publication back. */
    case Unpublish = 'unpublish';

    /** 2.3 (`published_spaces`): mark a page of the space published. */
    case PublishPage = 'publish_page';

    /** 2.3 (`published_spaces`): take a page's published mark back. */
    case UnpublishPage = 'unpublish_page';

    /** 2.4 (`trash.enabled`): move the space to the trash. */
    case Trash = 'trash';

    /** 2.4 (`trash.enabled`): bring the space back from the trash. */
    case Restore = 'restore';

    /** 2.7 (`creator_only.enabled`): turn the creator-only mode on (its creator only). */
    case CreatorOnlyOn = 'creator_only_on';

    /** 2.7 (`creator_only.enabled`): turn the creator-only mode off (its creator only). */
    case CreatorOnlyOff = 'creator_only_off';
}
