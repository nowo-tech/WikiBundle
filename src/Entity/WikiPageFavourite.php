<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\WikiBundle\QuickAccess\DoctrineWikiFavouriteStore;
use Nowo\WikiBundle\User\WikiUserId;
use Nowo\WikiBundle\ValueObject\Uuid;
use Nowo\WikiBundle\ValueObject\WikiStoredUserRef;

/**
 * 1.45 (`favourites.enabled`): a page one person starred. Per person (`user_id`, the user's `getId()` as a string, no
 * foreign key: the row is erased with `wiki:quick-access:erase-user`), deleted with its page. The list a person sees is
 * always filtered again for that person (tenant, space and page read rules); a row is never shown on its own.
 *
 * 2.18 (#601): `slot` numbers the person's favourites (`1..limit`, unique per person) so the limit holds under
 * concurrency without a locking read ({@see DoctrineWikiFavouriteStore}); rows written before 2.18 keep NULL until the
 * UPGRADING backfill. Used only by the kit's store (`favourites.store: null`).
 */
#[ORM\Entity]
#[ORM\Table(name: 'wiki_page_favourites')]
#[ORM\UniqueConstraint(name: 'wiki_page_favourite_unique', columns: ['user_id', 'page_id'])]
#[ORM\UniqueConstraint(name: 'wiki_page_favourite_slot', columns: ['user_id', 'slot'])]
#[ORM\Index(name: 'wiki_page_favourite_user', columns: ['user_id', 'created_at'])]
class WikiPageFavourite
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    /** 2.18: the person's slot (`1..limit`); null for a row written before 2.18 and not backfilled. */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $slot;

    /**
     * @param WikiPage $page the starred page
     * @param string $userId the person's id ({@see WikiUserId})
     * @param int|null $slot 2.18: the person's slot (null: none, as a row written before 2.18)
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: WikiPage::class)]
        #[ORM\JoinColumn(name: 'page_id', nullable: false, onDelete: 'CASCADE')]
        private WikiPage $page,
        #[ORM\Column(name: 'user_id', type: 'string', length: WikiStoredUserRef::MAX_LENGTH)]
        private string $userId,
        ?int $slot = null,
    ) {
        $this->slot      = $slot;
        $this->id        = Uuid::generate()->toString();
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getPage(): WikiPage
    {
        return $this->page;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    /** 2.18: the person's slot, or null (a row written before 2.18). */
    public function getSlot(): ?int
    {
        return $this->slot;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
