<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tree;

use Nowo\WikiBundle\Entity\WikiPage;
use RuntimeException;

/**
 * 2.12.0: a bulk action of the page tree refused as a whole; nothing was written. `$reason`:
 *
 * - `not_found`: a selected page (or the new parent) is missing, archived, of another wiki or not readable — never
 *   named, so a hidden page is never revealed;
 * - `forbidden`: the person may not take the action on `$page` (a page they may read: named; null: on the wiki);
 * - `forbidden_parent`: a move under `$page` (null: to the top level) the person may not make;
 * - `invalid_parent`: the new parent is a selected page or below one;
 * - `too_deep` / `cycle`: the mover's refusals (tree.max_depth, a cycle);
 * - `forbidden_subtree`: a delete of `$page` would take a sub-page the person may not see or delete (audit ZLF-I-1;
 *   that sub-page is never named);
 * - `conflict`: another request changed one of the pages meanwhile (stale parent, already archived or in the trash).
 */
final class WikiTreeBulkRefusedException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?WikiPage $page = null,
    ) {
        parent::__construct('Bulk tree action refused: ' . $reason . '.');
    }
}
