<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

/**
 * 2.15 (Beacon spec 325): a problem finish() found with one page: `parent_missing` (its parent was never imported:
 * the page stays at the top level, and a later session may still bring the parent) or `parent_cycle` (the parent is
 * the page itself or one of its sub-pages: left where it is) or `too_deep` (under the parent the page would be deeper
 * than `tree.max_depth`: left where it is).
 */
final readonly class WikiImportIssue
{
    public const PARENT_MISSING = 'parent_missing';

    public const PARENT_CYCLE = 'parent_cycle';

    /** 2.15 (audit ZQS-L2): under its parent the page (or its deepest sub-page) would be deeper than `tree.max_depth`. */
    public const TOO_DEEP = 'too_deep';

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
