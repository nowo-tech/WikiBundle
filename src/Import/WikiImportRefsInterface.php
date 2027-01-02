<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import;

use Nowo\WikiBundle\Import\Model\WikiImportRefCursor;
use Nowo\WikiBundle\Import\Model\WikiImportRefRecord;
use Nowo\WikiBundle\Import\Model\WikiImportRefSummary;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccess;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.18 (#599, Beacon): the page mappings the import port ({@see WikiImportInterface}) wrote, for a host that shows
 * what was imported and whether it was edited in the wiki since, and that lets a person forget mappings (the next
 * import of the same source page then creates a new page). Separate from the import port; registered (public alias)
 * with `import_api.enabled` only. Stateless (worker mode).
 *
 * The reads ({@see self::pageRefs()}, {@see self::summary()}) ask no policy: **the host must authorise before calling**
 * (which spaces the person may see). They only need `import_api.enabled`. **Page ACLs are not applied** (audit
 * ZVV-L4): a page the person may not view (View refused on it or on an ancestor, a creator-only space) is listed and
 * counted like any other, with its title. Either filter the records through {@see WikiQuickAccess::readablePages()}
 * before showing them, or limit these reads to people with Manage on the space. {@see self::forget()} asks the host's
 * {@see WikiImportPolicyInterface::mayImport()} (and the creator-only rule), as every write of the import port.
 *
 * A page is "edited since import" when its current revision is not the revision the import wrote last (a later
 * revision, or the import's one pruned from the history since); unknown (null) for a mapping written before 2.18.
 */
interface WikiImportRefsInterface
{
    /** The most page mappings {@see self::pageRefs()} returns per call. */
    public const MAX_LIMIT = 500;

    /**
     * The page mappings of the source in the spaces, ordered by space id, page id and mapping id, keyset-paginated: pass
     * the cursor of the last record ({@see WikiImportRefCursor::after()}) for the next page. Pages in the trash and
     * archived pages are included (flagged). No page ACL is applied (titles included): filter the records through
     * `WikiQuickAccess::readablePages()` or call this for people with Manage only.
     *
     * @param list<string> $spaceIds the spaces (ids, matched exactly)
     * @param string $source the source system (`clickup`)
     * @param list<string>|null $pageIds only these wiki pages (null: all)
     * @param int $limit 1 to {@see self::MAX_LIMIT}
     *
     * @throws WikiImportException `import_disabled`, `invalid_source`
     *
     * @return list<WikiImportRefRecord>
     */
    public function pageRefs(array $spaceIds, string $source, ?array $pageIds = null, int $limit = 100, ?WikiImportRefCursor $cursor = null): array;

    /**
     * Per space, how many pages of the source are mapped, how many of them were edited in the wiki since the import
     * and for how many that is unknown (mappings written before 2.18). Pages in the trash are not counted. A space
     * without mappings is left out. The counts are aggregated in SQL per space and source, so they rely on the binary
     * collation of `space_id` and `source` (the exact-key columns, REQ-SEC-006) to keep look-alike values apart. No
     * page ACL is applied: the counts include pages the person may not view, so show them to people with Manage only.
     *
     * @param list<string> $spaceIds the spaces (ids, matched exactly)
     *
     * @throws WikiImportException `import_disabled`, `invalid_source`
     *
     * @return array<string, WikiImportRefSummary> by space id
     */
    public function summary(array $spaceIds, string $source): array;

    /**
     * Forgets the mappings of the given pages: their page mappings and the file mappings of those pages only (the pages
     * and attachments stay). One unit, no locking read, by chunks of 500 pages. Fails closed: the host's policy is asked
     * with the actor (null: a console job) first, and a refusal deletes nothing.
     *
     * @param list<string> $pageIds wiki page ids
     * @param WikiUserRef|null $actor the host user who asks (null: a console job)
     *
     * @throws WikiImportException `import_disabled`, `space_not_found`, `import_forbidden`, `invalid_source`, `conflict`
     *
     * @return int the mappings deleted
     */
    public function forget(string $spaceId, string $source, array $pageIds, ?WikiUserRef $actor = null): int;
}
