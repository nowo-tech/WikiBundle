<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\WikiBundle\Import\WikiImportInterface;
use Nowo\WikiBundle\ValueObject\Uuid;

/**
 * 2.15 (`import_api.enabled`, Beacon spec 325): the mapping of one object a host imported through
 * {@see WikiImportInterface} to its wiki row. `(space_id, source, kind, external_id)` is
 * unique and decides idempotency: the same external id of the same source in the same space is always the same page
 * (or file). The space carries the tenant (its owner scope), so two tenants never share a mapping.
 *
 * A `page` row maps to its page (`page_id`); a `file` row to the page the file is attached to and the attachment
 * (`attachment_id`). `parent_external_id` holds the parent a page asked for while that parent is not imported yet
 * (resolved by `finish()`); `position` is the place among its siblings the source gave. `session_key` and `outcome` are
 * the last session that touched the row and what it did (`created`, `updated`, `unchanged`, `skipped`): the session's
 * report is read from them. `source_updated_at` and `meta` are what the last upsert said about the source page (a
 * re-import that is not newer writes nothing). Deleted with its page or space.
 */
#[ORM\Entity]
#[ORM\Table(name: 'wiki_import_refs')]
#[ORM\UniqueConstraint(name: 'wiki_import_ref_unique', columns: ['space_id', 'source', 'kind', 'external_id'])]
#[ORM\Index(name: 'wiki_import_ref_session', columns: ['space_id', 'source', 'session_key'])]
class WikiImportRef
{
    /** A page mapping. */
    public const KIND_PAGE = 'page';

    /** A file (attachment) mapping. */
    public const KIND_FILE = 'file';

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(name: 'attachment_id', type: 'string', length: 36, nullable: true)]
    private ?string $attachmentId = null;

    #[ORM\Column(name: 'parent_external_id', type: 'string', length: 191, nullable: true)]
    private ?string $parentExternalId = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $position = 0;

    /** When the source last changed the page, as the last upsert said (null: it said nothing). */
    #[ORM\Column(name: 'source_updated_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $sourceUpdatedAt = null;

    /** @var array<string, scalar|null>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $meta = null;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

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
     * What the last upsert said about the source page: its change time and its meta map.
     *
     * @param array<string, scalar|null> $meta
     */
    public function describe(?DateTimeImmutable $sourceUpdatedAt, array $meta): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->sourceUpdatedAt = $sourceUpdatedAt;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->meta = $meta === [] ? null : $meta;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Records what a session did with the mapped object.
     *
     * @param string $sessionKey the session
     * @param string $outcome `created`, `updated`, `unchanged` or `skipped`
     */
    public function touch(string $sessionKey, string $outcome): void
    {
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
     * The parent the page asked for while it is not imported yet (null once resolved) and its place among siblings.
     */
    public function placeUnder(?string $parentExternalId, int $position): void
    {
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->parentExternalId = $parentExternalId;
        // @igor-ignore - Doctrine entity state (one row), not a shared worker service.
        $this->position = $position;
    }
}
