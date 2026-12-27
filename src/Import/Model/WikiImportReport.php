<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

/**
 * 2.15 (Beacon spec 325): what a session did, answered by finish(). Counts are read from the mappings the session
 * touched last (a resumed session with the same key counts what it did across processes): `created`, `updated`,
 * `unchanged`, `skipped` (pages), `files_created`, `files_unchanged`, `files_skipped`, and `parents_resolved` (pages
 * placed under a parent that arrived after them). `issues` lists the pages finish() could not place.
 */
final readonly class WikiImportReport
{
    /**
     * @param string $sessionKey The session
     * @param string $spaceId The space imported into
     * @param string $source The source system
     * @param array<string, int> $counts The totals
     * @param list<WikiImportIssue> $issues The pages left unplaced
     */
    public function __construct(
        public string $sessionKey,
        public string $spaceId,
        public string $source,
        public array $counts = [],
        public array $issues = [],
    ) {
    }

    /**
     * One total (0 when none).
     *
     * @param string $key The count's name
     */
    public function count(string $key): int
    {
        return $this->counts[$key] ?? 0;
    }
}
