<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ValueObject;

use DateTimeImmutable;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;

/**
 * A wiki space as host ports and events see it (1.36.0, REQ-ARCH-001 rules 1 and 3): copied from the bundle's
 * `WikiSpace` row when the port is called, so a host never holds the entity. Build one with
 * `Port\WikiSnapshots::space()`.
 */
final readonly class WikiSpaceSnapshot
{
    /**
     * @param string $id space id (UUID)
     * @param string $slug space slug, unique per owner
     * @param string $name display name
     * @param WikiSpaceOwnerScope $ownerScopeType owner kind (team or user)
     * @param string $ownerScopeId owner id, exactly as stored
     * @param DateTimeImmutable $createdAt creation time
     * @param DateTimeImmutable $updatedAt last change of the space row
     * @param string|null $icon UX icon name such as `tabler:book` (1.32); null for the default icon
     * @param DateTimeImmutable|null $archivedAt when the space was archived (1.50); null while it is active
     * @param int $version optimistic lock version of rename, archive and unarchive (1.50)
     * @param DateTimeImmutable|null $publishedAt 2.3: when the space was published as a knowledge base; null while it is not
     * @param DateTimeImmutable|null $trashedAt 2.4: when the space was moved to the trash; null while it is not
     */
    public function __construct(
        public string $id,
        public string $slug,
        public string $name,
        public WikiSpaceOwnerScope $ownerScopeType,
        public string $ownerScopeId,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?string $icon = null,
        public ?DateTimeImmutable $archivedAt = null,
        public int $version = 1,
        public ?DateTimeImmutable $publishedAt = null,
        public ?DateTimeImmutable $trashedAt = null,
    ) {
    }

    /** 2.4: whether the space is in the trash. */
    public function isTrashed(): bool
    {
        return $this->trashedAt instanceof DateTimeImmutable;
    }

    /** 2.3: whether the space is published as a knowledge base. */
    public function isPublished(): bool
    {
        return $this->publishedAt instanceof DateTimeImmutable;
    }

    /** Whether the space is archived (1.50). */
    public function isArchived(): bool
    {
        return $this->archivedAt instanceof DateTimeImmutable;
    }
}
