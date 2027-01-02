<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tree;

use Nowo\WikiBundle\Entity\WikiPage;

/**
 * 2.19 (`tree.lazy`): one branch of a page tree for `tree/children` ({@see WikiTreeLazyLoader::children()}).
 *
 * @internal
 */
final readonly class WikiLazyBranch
{
    /**
     * @param list<WikiPage> $children the readable children, in tree order
     * @param array<string, true> $parents the children that have a readable child
     * @param bool $more whether readable children were left out (the last row is "more")
     * @param int $level the children's level in the tree (root pages are level 1)
     */
    public function __construct(
        public WikiPage $parent,
        public array $children,
        public array $parents,
        public bool $more,
        public int $level = 2,
    ) {
    }
}
