<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Trash;

/**
 * 2.4: what a trash batch holds — a page and its sub-pages, or a whole space.
 */
enum WikiTrashKind: string
{
    /** A page and its sub-pages (1.14). */
    case Page = 'page';

    /** A space with everything in it (2.4). */
    case Space = 'space';
}
