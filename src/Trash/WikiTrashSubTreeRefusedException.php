<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Trash;

use Nowo\WikiBundle\Entity\WikiPage;
use RuntimeException;

/**
 * 2.4 (audit ZHC-L-2): {@see WikiTrashService::delete()} with a `$mayTake` rule refused a page of the deletion (or the
 * space was too large to check every page). Nothing was written. The REST API answers 403 `TOKEN_001`.
 *
 * 2.12.0: `$root` is the deleted page the refused page belongs to (null: the space was too large to check).
 */
final class WikiTrashSubTreeRefusedException extends RuntimeException
{
    public function __construct(string $message, public readonly ?WikiPage $root = null)
    {
        parent::__construct($message);
    }
}
