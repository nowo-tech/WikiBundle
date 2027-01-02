<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\WikiBundle\Import\WikiImportInterface;
use Nowo\WikiBundle\Import\WikiImportRefsInterface;
use Nowo\WikiBundle\ValueObject\Uuid;

use function array_filter;
use function array_slice;
use function array_unique;
use function array_values;
use function explode;
use function implode;

/**
 * 2.15 (`import_api.enabled`, Beacon spec 325): the mapping of one object a host imported through
 * {@see WikiImportInterface} to its wiki row. `(space_id, source, kind, external_id)` is
 * unique and decides idempotency: the same external id of the same source in the same space is always the same page
 * (or file). The space carries the tenant (its owner scope), so two tenants never share a mapping.
 *
 * A `page` row maps to its page (`page_id`); a `file` row to the page the file is attached to and the attachment
 * (`attachment_id`). `parent_external_id` holds the parent a page asked for while that parent is not imported yet
 * (resolved by `finish()`); `source_parent_external_id` and `position` are the placement the source gave last (the page
 * moves only when that changes, audit ZQS-L2). `session_key` and `outcome` are the last session that touched the row
 * and the most it did in that session (`created` > `updated` > `unchanged` > `skipped`, never lowered within one
 * session, audit ZQS-L1): the session's report is read from them. `source_updated_at`, `import_hashes` and `meta` are
 * what the upserts said about the source page: an older source time writes nothing, a newer one writes, an equal one
 * (or none) writes only when the title or body are none of the imports seen since the source time last moved forward
 * (`import_hashes`: up to {@see self::MAX_IMPORT_HASHES} SHA-256 hashes, space-separated, oldest first; audits ZQS-M1
 * and ZQS-v-M1), so a raw-then-rewrite pass run again on an unchanged source writes nothing.
 * Deleted with its page or space.
 *
 * 2.18 (#599): `import_revision_id` is the page revision the import wrote last (the current revision on create, the
 * revision an update saved); no foreign key, so a pruned revision leaves the id behind. The page was edited in the wiki
 * since the import when its current revision is another one ({@see WikiImportRefsInterface}); null for a mapping
 * written before 2.18 (unknown). `(space_id, source, kind, page_id)` serves the reads by page of that port.
 */
#[ORM\Entity]
#[ORM\Table(name: 'wiki_import_refs')]
#[ORM\UniqueConstraint(name: 'wiki_import_ref_unique', columns: ['space_id', 'source', 'kind', 'external_id'])]
#[ORM\Index(name: 'wiki_import_ref_session', columns: ['space_id', 'source', 'session_key'])]
#[ORM\Index(name: 'wiki_import_ref_page', columns: ['space_id', 'source', 'kind', 'page_id'])]
class WikiImportRef
{
    /** A page mapping. */
    public const KIND_PAGE = 'page';

    /** A file (attachment) mapping. */
    public const KIND_FILE = 'file';

    /** How many import hashes are kept for one source time (the oldest is dropped first). */
    public const MAX_IMPORT_HASHES = 8;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(name: 'attachment_id', type: 'string', length: 36, nullable: true)]
    private ?string $attachmentId = null;

    #[ORM\Column(name: 'parent_external_id', type: 'string', length: 191, nullable: true)]
    private ?string $parentExternalId = null;

    /** The parent the source gave last (null: the top level). */
    #[ORM\Column(name: 'source_parent_external_id', type: 'string', length: 191, nullable: true)]
    private ?string $sourceParentExternalId = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $position = 0;

    /**
     * SHA-256 (hex) hashes of the title, format and content of the imports seen since the source time last moved
     * forward, space-separated, oldest first, at most {@see self::MAX_IMPORT_HASHES} (8 × 64 + 7 = 519 characters).
     */
    #[ORM\Column(name: 'import_hashes', type: 'string', length: 519, nullable: true)]
    private ?string $importHashes = null;

    /** When the source last changed the page, as the last upsert said (null: it said nothing). */
    #[ORM\Column(name: 'source_updated_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $sourceUpdatedAt = null;

    /** @var array<string, scalar|null>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $meta = null;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    /** 2.18: the revision the import wrote last (no foreign key); null for a mapping written before 2.18. */
    #[ORM\Column(name: 'import_revision_id', type: 'string', length: 36, nullable: true)]
    private ?string $importRevisionId = null;

    /**
     * A new mapping (unpersisted).
     *
     * @param WikiSpace $space the space imported into
     * @param string $source the source system (`clickup`)
     * @param string $kind {@see self::KIND_PAGE} or {@see self::KIND_FILE}
     * @param string $externalId the object's id in the source
     * @param WikiPage $page the page (a file: the page it is attached to)
     * @param string $sessionKey the session that wrote it
     * @param string $outcome what that session did
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: WikiSpace::class)]
        #[ORM\JoinColumn(name: 'space_id', nullable: false, onDelete: 'CASCADE')]
        private WikiSpace $space,
        #[ORM\Column(type: 'string', length: 32)]
        private string $source,
        #[ORM\Column(type: 'string', length: 8)]
        private string $kind,
        #[ORM\Column(name: 'external_id', type: 'string', length: 191)]
        private string $externalId,
        #[ORM\ManyToOne(targetEntity: WikiPage::class)]
        #[ORM\JoinColumn(name: 'page_id', nullable: false, onDelete: 'CASCADE')]
        private WikiPage $page,
        #[ORM\Column(name: 'session_key', type: 'string', length: 64)]
        private string $sessionKey,
        #[ORM\Column(type: 'string', length: 16)]
        private string $outcome,
    ) {
        $this->id        = Uuid::generate()->toString();
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getSpace(): WikiSpace
    {
        return $this->space;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getExternalId(): string
    {
        return $this->externalId;
    }

    public function getPage(): WikiPage
    {
        return $this->page;
    }

    public function getAttachmentId(): ?string
    {
        return $this->attachmentId;
    }

    public function getParentExternalId(): ?string
    {
        return $this->parentExternalId;
    }

    public function getSourceParentExternalId(): ?string
    {
        return $this->sourceParentExternalId;
    }

    /**
     * The import hashes seen since the source time last moved forward, oldest first.
     *
     * @return list<string>
     */
    public function getImportHashes(): array
    {
        return $this->importHashes === null ? [] : array_values(array_filter(explode(' ', $this->importHashes), static fn (string $hash): bool => $hash !== ''));
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getSessionKey(): string
    {
        return $this->sessionKey;
    }

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    public function getSourceUpdatedAt(): ?DateTimeImmutable
    {
        return $this->sourceUpdatedAt;
    }

    /**
     * @return array<string, scalar|null>
     */
    public function getMeta(): array
    {
        return $this->meta ?? [];
    }

    /**
     * What the upserts said about the source page: its change time, its meta map and the hashes of what was imported
     * since that time (only the newest {@see self::MAX_IMPORT_HASHES} are kept).
     *
     * @param array<string, scalar|null> $meta
     * @param list<string> $importHashes oldest first
     */
    public function describe(?DateTimeImmutable $sourceUpdatedAt, array $meta, array $importHashes = []): void
    {
        $importHashes = array_slice(array_values(array_unique($importHashes)), -self::MAX_IMPORT_HASHES);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->importHashes = $importHashes === [] ? null : implode(' ', $importHashes);
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->sourceUpdatedAt = $sourceUpdatedAt;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->meta = $meta === [] ? null : $meta;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** 2.18: the revision the import wrote last, or null (a mapping written before 2.18, or a file mapping). */
    public function getImportRevisionId(): ?string
    {
        return $this->importRevisionId;
    }

    /**
     * 2.18 (#599): the revision the import just wrote (the page's current revision after a create, the revision an
     * update saved).
     */
    public function recordImportRevision(string $revisionId): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->importRevisionId = $revisionId;
    }

    /**
     * Records what a session did with the mapped object. Within one session the outcome is never lowered (audit
     * ZQS-L1): a page the session created stays `created` when the same session upserts it again (a rewrite pass), so
     * finish() indexes its backlinks and the report counts it once, as created.
     *
     * @param string $sessionKey the session
     * @param string $outcome `created`, `updated`, `unchanged` or `skipped`
     */
    public function touch(string $sessionKey, string $outcome): void
    {
        if ($sessionKey === $this->sessionKey && self::rank($outcome) < self::rank($this->outcome)) {
            $outcome = $this->outcome;
        }
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->sessionKey = $sessionKey;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->outcome = $outcome;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Points the mapping at another page (the mapped one was deleted for good and imported again).
     */
    public function repoint(WikiPage $page): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->page = $page;
    }

    /**
     * The attachment of a file mapping.
     */
    public function attach(string $attachmentId): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->attachmentId = $attachmentId;
    }

    /**
     * The placement the source gave (its parent, null: the top level, and its place among siblings) and the parent the
     * page still waits for (null: placed).
     */
    public function placeUnder(?string $pendingParentExternalId, ?string $sourceParentExternalId, int $position): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->parentExternalId = $pendingParentExternalId;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->sourceParentExternalId = $sourceParentExternalId;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->position = $position;
    }

    /** The order of outcomes within one session (higher wins). */
    private static function rank(string $outcome): int
    {
        return match ($outcome) {
            'created'   => 3,
            'updated'   => 2,
            'unchanged' => 1,
            default     => 0,
        };
    }
}
