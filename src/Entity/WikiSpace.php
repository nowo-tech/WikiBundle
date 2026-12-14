<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Security\WikiCreatorOnlyViewer;
use Nowo\WikiBundle\ValueObject\Uuid;
use Nowo\WikiBundle\ValueObject\WikiSpaceIcon;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * A wiki workspace (team or user scoped).
 */
#[ORM\Entity]
#[ORM\Table(name: 'wiki_spaces')]
#[ORM\UniqueConstraint(name: 'wiki_space_scope_slug', columns: ['owner_scope_type', 'owner_scope_id', 'slug'])]
class WikiSpace
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    /** 1.32: UX icon name such as `tabler:book`; null shows the default book icon. */
    #[ORM\Column(type: 'string', length: WikiSpaceIcon::MAX_LENGTH, nullable: true)]
    private ?string $icon = null;

    /** 1.50: when the space was archived (read-only, hidden from navigation and search); null while it is active. */
    #[ORM\Column(name: 'archived_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $archivedAt = null;

    /** 1.50: when a purge of the space started (it stays archived until the purge deletes it); null otherwise. */
    #[ORM\Column(name: 'purge_started_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $purgeStartedAt = null;

    /** 1.50: the optimistic lock of rename, archive and unarchive; raised by each of them. */
    #[ORM\Column(name: 'lock_version', type: 'integer', options: ['default' => 1])]
    private int $version = 1;

    /**
     * 2.3: when the space was published as a knowledge base (`published_spaces.enabled`); null while it is not. Mapped
     * only with the option on (the metadata listener drops the column otherwise).
     */
    #[ORM\Column(name: 'published_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $publishedAt = null;

    /**
     * 2.4: when the space was moved to the trash (`trash.enabled`); null while it is not. A trashed space is archived as
     * well and absent from every read path. Mapped only with the trash on (the metadata listener drops the trash
     * columns otherwise).
     */
    #[ORM\Column(name: 'trashed_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $trashedAt = null;

    /** 2.4: id of the person who moved the space to the trash; null for a trusted call or after their erasure. */
    #[ORM\Column(name: 'trashed_by', type: 'string', length: 128, nullable: true)]
    private ?string $trashedBy = null;

    /** 2.4: the trash batch of the space (its restore / purge handle); null while it is not in the trash. */
    #[ORM\Column(name: 'trash_batch_id', type: 'string', length: 36, nullable: true)]
    private ?string $trashBatchId = null;

    /** 2.4: the space was archived before it went to the trash (a restore leaves it archived). */
    #[ORM\Column(name: 'trash_was_archived', type: 'boolean', options: ['default' => false])]
    private bool $trashWasArchived = false;

    /** 2.4: pages of the space (archived included) when it went to the trash. */
    #[ORM\Column(name: 'trash_page_count', type: 'integer', options: ['default' => 0])]
    private int $trashPageCount = 0;

    /**
     * 2.7 (`creator_only.enabled`): id of the person who created the space ({@see WikiUserRef::$id});
     * null when it is not known (a space created before 2.7, or by a call that named nobody). Only the operator's
     * `wiki:space:recover-owner` changes it afterwards. Mapped only with the option on.
     */
    #[ORM\Column(name: 'creator_id', type: 'string', length: 128, nullable: true)]
    private ?string $creatorId = null;

    /**
     * 2.7 (`creator_only.enabled`): creator-only mode. Nobody but the creator may do anything on the space or learn that
     * it exists; it is never on without a creator. Mapped only with the option on.
     */
    #[ORM\Column(name: 'creator_only', type: 'boolean', options: ['default' => false])]
    private bool $creatorOnly = false;

    /**
     * Creates a space with a generated UUID and both timestamps set to now.
     *
     * @param string $slug URL-safe slug, unique within the owner scope
     * @param string $name display name
     * @param WikiSpaceOwnerScope $ownerScopeType kind of owner (team or user)
     * @param string $ownerScopeId identifier of the owning team or user
     */
    public function __construct(
        #[ORM\Column(type: 'string', length: 120)]
        private string $slug,
        #[ORM\Column(type: 'string', length: 255)]
        private string $name,
        #[ORM\Column(name: 'owner_scope_type', type: 'string', length: 16, enumType: WikiSpaceOwnerScope::class)]
        private WikiSpaceOwnerScope $ownerScopeType,
        #[ORM\Column(name: 'owner_scope_id', type: 'string', length: 64)]
        private string $ownerScopeId,
    ) {
        $this->id        = Uuid::generate()->toString();
        $now             = new DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * Returns the space identifier (UUID string).
     *
     * @return string space UUID
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * Returns the space slug.
     *
     * @return string URL-safe slug, unique within the owner scope
     */
    public function getSlug(): string
    {
        return $this->slug;
    }

    /**
     * Returns the space display name.
     *
     * @return string display name
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Changes the space display name and refreshes the update timestamp.
     *
     * @param string $name new display name
     */
    public function setName(string $name): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->name = $name;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Changes the slug (1.50, rename). The caller validates it and checks it is free within the owner scope.
     *
     * @param string $slug new URL-safe slug
     */
    public function changeSlug(string $slug): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->slug = $slug;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * When the space was archived (1.50), or null while it is active.
     */
    public function getArchivedAt(): ?DateTimeImmutable
    {
        return $this->archivedAt;
    }

    /**
     * Whether the space is archived (1.50): read-only, hidden from navigation and search.
     */
    public function isArchived(): bool
    {
        return $this->archivedAt instanceof DateTimeImmutable;
    }

    /**
     * Archives (`true`) or brings back (`false`) the space (1.50) and refreshes the update timestamp.
     */
    public function changeArchived(bool $archived): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->archivedAt = $archived ? new DateTimeImmutable() : null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
        // 2.3 (audit ZEM-L3): archiving takes the knowledge-base publication back; unarchiving never republishes.
        if ($archived) {
            // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
            $this->publishedAt = null;
        }
    }

    /**
     * When a purge of the space started (1.50), or null.
     */
    public function getPurgeStartedAt(): ?DateTimeImmutable
    {
        return $this->purgeStartedAt;
    }

    /**
     * Records that a purge started (1.50): the space is archived and stays so until the purge deletes it.
     */
    public function startPurge(): void
    {
        if (!$this->isArchived()) {
            // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
            $this->archivedAt = new DateTimeImmutable();
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->purgeStartedAt ??= new DateTimeImmutable();
    }

    /**
     * The optimistic lock version (1.50): raised by every rename, archive and unarchive.
     */
    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * Raises the optimistic lock version (1.50).
     */
    public function bumpVersion(): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        ++$this->version;
    }

    /**
     * 2.3: when the space was published as a knowledge base; null while it is not.
     */
    public function getPublishedAt(): ?DateTimeImmutable
    {
        return $this->publishedAt;
    }

    /**
     * 2.3: whether the space is published as a knowledge base.
     */
    public function isPublished(): bool
    {
        return $this->publishedAt instanceof DateTimeImmutable;
    }

    /**
     * 2.3: publishes the space (keeps the first publication time when it already is) or takes it back.
     */
    public function changePublished(bool $published): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->publishedAt = $published ? ($this->publishedAt ?? new DateTimeImmutable()) : null;
    }

    /**
     * 2.4: when the space was moved to the trash; null while it is not.
     */
    public function getTrashedAt(): ?DateTimeImmutable
    {
        return $this->trashedAt;
    }

    /**
     * 2.4: whether the space is in the trash (absent from every read path until it is restored or purged).
     */
    public function isTrashed(): bool
    {
        return $this->trashedAt instanceof DateTimeImmutable;
    }

    /**
     * 2.4: id of the person who moved the space to the trash; null for a trusted call or after their erasure.
     */
    public function getTrashedBy(): ?string
    {
        return $this->trashedBy;
    }

    /**
     * 2.4: the trash batch of the space; null while it is not in the trash.
     */
    public function getTrashBatchId(): ?string
    {
        return $this->trashBatchId;
    }

    /**
     * 2.4: whether the space was archived before it went to the trash.
     */
    public function trashWasArchived(): bool
    {
        return $this->trashWasArchived;
    }

    /**
     * 2.4: pages of the space when it went to the trash.
     */
    public function getTrashPageCount(): int
    {
        return $this->trashPageCount;
    }

    /**
     * 2.4: moves the space to the trash: it is archived too (when it was not, which a restore undoes), so every read
     * path that leaves archived spaces out leaves it out as well; the access checker hides it from everyone.
     *
     * @param string $batchId the trash batch (restore / purge handle)
     * @param string|null $trashedBy id of the person, null for a trusted call
     * @param int $pageCount pages of the space (archived included)
     */
    public function moveToTrash(string $batchId, ?string $trashedBy, int $pageCount): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->trashWasArchived = $this->isArchived();
        if (!$this->isArchived()) {
            $this->changeArchived(true);
        }
        $now = new DateTimeImmutable();
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->trashedAt = $now;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->trashedBy = $trashedBy;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->trashBatchId = $batchId;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->trashPageCount = $pageCount;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = $now;
    }

    /**
     * 2.4: takes the space out of the trash; it stays archived only when it was archived before.
     */
    public function restoreFromTrash(): void
    {
        if (!$this->trashWasArchived) {
            $this->changeArchived(false);
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->trashedAt = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->trashedBy = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->trashBatchId = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->trashWasArchived = false;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->trashPageCount = 0;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * 2.7: id of the person who created the space; null when it is not known.
     */
    public function getCreatorId(): ?string
    {
        return $this->creatorId;
    }

    /**
     * 2.7: whether the space is in creator-only mode.
     */
    public function isCreatorOnly(): bool
    {
        return $this->creatorOnly;
    }

    /**
     * 2.7: whether the user id is the creator of the space, byte for byte (an unknown creator or user is nobody).
     *
     * @param string|null $userId the viewer's id as {@see WikiCreatorOnlyViewer::idOf()}
     *                            gives it — its class checked against `user_class` / `accepted_user_classes` (audit
     *                            ZJO-1); never a bare `getId()`, which another user class can share. Null: nobody.
     */
    public function isCreator(?string $userId): bool
    {
        return $userId !== null && $this->creatorId !== null && $userId === $this->creatorId;
    }

    /**
     * 2.7: whether the creator-only mode hides the space from the user id: the mode is on and the id is not the
     * creator's (an unknown user, or a space without a known creator, is hidden too).
     *
     * @param string|null $userId the viewer's id from {@see WikiCreatorOnlyViewer::idOf()}
     *                            (as for {@see self::isCreator()}); null when it has none
     */
    public function isHiddenFrom(?string $userId): bool
    {
        return $this->creatorOnly && !$this->isCreator($userId);
    }

    /**
     * 2.7: records the creator of a new space (the create operation, before the row is written). Refused once a creator
     * is known: only {@see self::changeCreator()} (the operator's recovery) replaces it.
     *
     * @param string $creatorId the creator's id
     *
     * @throws InvalidArgumentException when the id is empty or a creator is already recorded
     */
    public function recordCreator(string $creatorId): void
    {
        if ($creatorId === '' || $this->creatorId !== null) {
            throw new InvalidArgumentException('The creator of a space is recorded once, with a non-empty id.');
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->creatorId = $creatorId;
    }

    /**
     * 2.7: the operator's recovery: names another person as the creator (the mode is left as it is).
     *
     * @param string $creatorId the new creator's id
     *
     * @throws InvalidArgumentException when the id is empty
     */
    public function changeCreator(string $creatorId): void
    {
        if ($creatorId === '') {
            throw new InvalidArgumentException('The creator id must not be empty.');
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->creatorId = $creatorId;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * 2.7: turns the creator-only mode on or off. Turning it on needs a known creator and takes a knowledge-base
     * publication back (a public space would not be the creator's alone).
     *
     * @throws InvalidArgumentException when it is turned on for a space without a known creator
     */
    public function changeCreatorOnly(bool $creatorOnly): void
    {
        if ($creatorOnly && $this->creatorId === null) {
            throw new InvalidArgumentException('A space without a known creator cannot be creator-only.');
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->creatorOnly = $creatorOnly;
        if ($creatorOnly) {
            // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
            $this->publishedAt = null;
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Returns the kind of owner of the space.
     *
     * @return WikiSpaceOwnerScope owner scope type (team or user)
     */
    public function getOwnerScopeType(): WikiSpaceOwnerScope
    {
        return $this->ownerScopeType;
    }

    /**
     * Returns the identifier of the owning team or user.
     *
     * @return string owner scope identifier
     */
    public function getOwnerScopeId(): string
    {
        return $this->ownerScopeId;
    }

    /**
     * Returns when the space was created.
     *
     * @return DateTimeImmutable creation date
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Returns when the space was last modified.
     *
     * @return DateTimeImmutable last modification date
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Returns the UX icon name of the space (1.32).
     *
     * @return string|null icon name such as `tabler:book`, or null for the default book icon
     */
    public function getIcon(): ?string
    {
        return $this->icon;
    }

    /**
     * Sets or clears the UX icon name of the space (1.32) and refreshes the update timestamp.
     *
     * @param string|null $icon `<prefix>:<name>` (lowercase letters, digits, dashes; max 64 characters), or null
     * @param list<string> $allowedPrefixes accepted icon set prefixes (`space_icon.allowed_prefixes`)
     *
     * @throws InvalidArgumentException when the value is not a valid icon name
     */
    public function setIcon(?string $icon, array $allowedPrefixes = WikiSpaceIcon::DEFAULT_PREFIXES): void
    {
        if ($icon !== null) {
            WikiSpaceIcon::assertValid($icon, $allowedPrefixes);
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->icon = $icon;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
    }
}
