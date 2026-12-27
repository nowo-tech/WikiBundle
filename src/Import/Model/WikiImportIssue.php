<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

/**
 * 2.15 (Beacon spec 325): a problem finish() found with one page: `parent_missing` (its parent was never imported:
 * the page stays at the top level, and a later session may still bring the parent) or `parent_cycle` (the parent is
 * the page itself or one of its sub-pages: left where it is).
 */
final readonly class WikiImportIssue
{
    public const PARENT_MISSING = 'parent_missing';

    public const PARENT_CYCLE = 'parent_cycle';

    /**
     * @param string $externalId The page's id in the source
     * @param string $reason One of the constants
     */
    public function __construct(
        public string $externalId,
        public string $reason,
    ) {
    }
}
