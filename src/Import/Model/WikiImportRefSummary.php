<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

use Nowo\WikiBundle\Import\WikiImportRefsInterface;

/**
 * 2.18 (#599): the import mappings of one source in one space, as {@see WikiImportRefsInterface::summary()} counts
 * them (pages in the trash left out).
 */
final readonly class WikiImportRefSummary
{
    /**
     * @param int $pages the mapped pages
     * @param int $edited of those, the pages edited in the wiki since the import
     * @param int $unknown of those, the pages of mappings written before 2.18 (edited or not is unknown)
     */
    public function __construct(
        public int $pages,
        public int $edited,
        public int $unknown,
    ) {
    }
}
