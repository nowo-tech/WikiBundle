<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tree;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Service\WikiPageTreeBuilder;

/**
 * 2.19 (`tree.lazy`): the open part of a page tree ({@see WikiTreeLazyLoader::skeleton()}).
 *
 * @internal
 */
final readonly class WikiLazyTree
{
    /**
     * @param list<array{page: WikiPage, children: list<mixed>}> $tree the rendered readable rows, nested as {@see WikiPageTreeBuilder::build()}
     * @param array<string, true> $parents the rendered rows that have a readable child (rendered or in the probe)
     * @param bool $truncated whether readable rows were left out (the "more pages" notice)
     * @param WikiPage|null $prev the previous readable page in reading order (page_nav)
     * @param WikiPage|null $next the next readable page in reading order (page_nav)
     */
    public function __construct(
        public array $tree,
        public array $parents,
        public bool $truncated,
        public ?WikiPage $prev = null,
        public ?WikiPage $next = null,
    ) {
    }
}
