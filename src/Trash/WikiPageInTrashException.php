<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Trash;

use RuntimeException;

/**
 * 2.4 (audit ZHB-M-1, `trash.enabled`): an unarchive of a page that is in the trash (or whose space is): it comes back
 * with its deletion only, through the trash's restore. Nothing was written. The REST API answers 404.
 */
final class WikiPageInTrashException extends RuntimeException
{
}
