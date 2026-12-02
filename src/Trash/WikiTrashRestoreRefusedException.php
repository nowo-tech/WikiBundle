<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Trash;

use Nowo\WikiBundle\Event\WikiEvents;
use RuntimeException;

/**
 * 2.4: a {@see WikiEvents::TRASH_RESTORE_CHECK} listener refused a restore (a plan limit of the host). Nothing was
 * written; the message is the listener's reason, meant for the person.
 */
final class WikiTrashRestoreRefusedException extends RuntimeException
{
}
