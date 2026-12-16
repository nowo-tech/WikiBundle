<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tree;

/**
 * 2.12.0 (`tree.multi_select`): a bulk action of the page tree on the selected pages.
 *
 * - `Move`: the selected pages (a selected page's selected descendants come with it) go under one new parent, after its
 *   current children, in the order of the selection.
 * - `Archive`: each selected page is archived (its sub-pages stay where they are, as the single Archive).
 * - `Delete`: each selected page goes to the trash with its sub-pages (one trash entry per top-most selected page).
 * - `Export`: one archive of the selected pages and their sub-pages the person may read.
 */
enum WikiTreeBulkAction: string
{
    case Move    = 'move';
    case Archive = 'archive';
    case Delete  = 'delete';
    case Export  = 'export';
}
