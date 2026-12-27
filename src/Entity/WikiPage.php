<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Nowo\WikiBundle\Service\WikiPageIconService;
use Nowo\WikiBundle\Service\WikiPageMover;
use Nowo\WikiBundle\ValueObject\Uuid;
use Nowo\WikiBundle\ValueObject\WikiSpaceIcon;

/**
 * A page inside a wiki space (tree via parent reference).
 */
#[ORM\Entity]
#[ORM\Table(name: 'wiki_pages')]
#[ORM\UniqueConstraint(name: 'wiki_page_space_slug', columns: ['space_id', 'slug'])]
class WikiPage
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(type: 'integer')]
    private int $position = 0;

    #[ORM\ManyToOne(targetEntity: WikiPageRevision::class)]
    #[ORM\JoinColumn(name: 'current_revision_id', nullable: true, onDelete: 'SET NULL')]
    private ?WikiPageRevision $currentRevision = null;

    #[ORM\Column(name: 'archived_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $archivedAt = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    /** 1.38: UX icon name such as `tabler:rocket` (the space icon's format); null shows no icon. */
    #[ORM\Column(type: 'string', length: WikiSpaceIcon::MAX_LENGTH, nullable: true)]
    private ?string $icon = null;

    /**
     * 2.3: when the page was marked published (`published_spaces.enabled`); null while it is not. Public only while its
     * space is published too. Mapped only with the option on.
     */
    #[ORM\Column(name: 'published_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $publishedAt = null;

    /** 2.3: optimistic lock version of publish and unpublish (raised by each change). Mapped only with the option on. */
    #[ORM\Column(name: 'publish_version', type: 'integer', options: ['default' => 1])]
    private int $publishVersion = 1;

    /**
     * Creates a page with a generated UUID and both timestamps set to now.
     *
     * @param WikiSpace $space space the page belongs to
     * @param string $slug URL-safe slug, unique within the space
     * @param string $title page title
     * @param WikiPage|null $parent parent page, or null for a root page
     */
    public function __construct(#[ORM\ManyToOne(targetEntity: WikiSpace::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private WikiSpace $space, #[ORM\Column(type: 'string', length: 120)]
        private string $slug, #[ORM\Column(type: 'string', length: 255)]
        private string $title, #[ORM\ManyToOne(targetEntity: self::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?self $parent = null)
    {
        $this->id        = Uuid::generate()->toString();
        $now             = new DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * Returns the page identifier (UUID string).
     *
     * @return string page UUID
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * Returns the space the page belongs to.
     *
     * @return WikiSpace owning space
     */
    public function getSpace(): WikiSpace
    {
        return $this->space;
    }

    /**
     * Returns the page slug.
     *
     * @return string URL-safe slug, unique within the space
     */
    public function getSlug(): string
    {
        return $this->slug;
    }

    /**
     * Returns the page title.
     *
     * @return string page title
     */
    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * Changes the page title and refreshes the update timestamp.
     *
     * @param string $title new page title
     */
    public function setTitle(string $title): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->title = $title;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Returns the parent page.
     *
     * @return WikiPage|null parent page, or null for a root page
     */
    public function getParent(): ?self
    {
        return $this->parent;
    }

    /**
     * Returns the sort position of the page among its siblings.
     *
     * @return int sort position
     */
    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * Changes the sort position of the page and refreshes the update timestamp.
     *
     * @param int $position new sort position among siblings
     */
    public function setPosition(int $position): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->position = $position;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Places the page under another parent (null: a root page) at a sort position (1.14, page tree moves). The caller
     * ({@see WikiPageMover}) checks the space, cycles and depth. The tree order is not
     * content: the update timestamp is left alone.
     *
     * @param WikiPage|null $parent new parent page, or null for a root page
     * @param int $position new sort position among the new siblings
     */
    public function moveTo(?self $parent, int $position): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->parent = $parent;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->position = $position;
    }

    /**
     * Returns the revision currently shown for the page.
     *
     * @return WikiPageRevision|null current revision, or null before the first revision is saved
     */
    public function getCurrentRevision(): ?WikiPageRevision
    {
        return $this->currentRevision;
    }

    /**
     * Sets the revision currently shown for the page and refreshes the update timestamp.
     *
     * @param WikiPageRevision|null $revision revision to show, or null to clear it
     */
    public function setCurrentRevision(?WikiPageRevision $revision): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->currentRevision = $revision;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Returns when the page was archived.
     *
     * @return DateTimeImmutable|null archive date, or null when the page is active
     */
    public function getArchivedAt(): ?DateTimeImmutable
    {
        return $this->archivedAt;
    }

    /**
     * Tells whether the page has been archived.
     *
     * @return bool true when an archive date is set
     */
    public function isArchived(): bool
    {
        return $this->archivedAt instanceof DateTimeImmutable;
    }

    /**
     * Marks the page as archived now and refreshes the update timestamp.
     */
    public function archive(): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->archivedAt = new DateTimeImmutable();
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
        // 2.3 (audit ZEM-L3): archiving (and trashing, which archives) takes the published mark back, so unarchiving or
        // restoring never republishes without a new decision.
        if ($this->publishedAt instanceof DateTimeImmutable) {
            $this->changePublished(false);
        }
    }

    /**
     * Returns when the page was created.
     *
     * @return DateTimeImmutable creation date
     */
    /**
     * Brings an archived page back (1.9).
     */
    public function unarchive(): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->archivedAt = null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * 2.15 (import port): the source's creation and change times of an imported page, kept instead of the import's.
     *
     * @param DateTimeImmutable|null $createdAt when the source created it (null: unchanged)
     * @param DateTimeImmutable $updatedAt when the source last changed it
     */
    public function importTimes(?DateTimeImmutable $createdAt, DateTimeImmutable $updatedAt): void
    {
        if ($createdAt instanceof DateTimeImmutable) {
            // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
            $this->createdAt = $createdAt;
        }
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->updatedAt = $updatedAt;
    }

    /**
     * Returns when the page was last modified.
     *
     * @return DateTimeImmutable last modification date
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Returns the UX icon name of the page (1.38).
     *
     * @return string|null icon name such as `tabler:rocket`, or null for no icon
     */
    public function getIcon(): ?string
    {
        return $this->icon;
    }

    /**
     * Sets or clears the UX icon name of the page (1.38) and refreshes the update timestamp. Writers go through
     * {@see WikiPageIconService}, which locks the page row in a unit of work.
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

    /**
     * 2.3: when the page was marked published; null while it is not.
     */
    public function getPublishedAt(): ?DateTimeImmutable
    {
        return $this->publishedAt;
    }

    /**
     * 2.3: whether the page is marked published (its space decides whether it is public).
     */
    public function isPublished(): bool
    {
        return $this->publishedAt instanceof DateTimeImmutable;
    }

    /**
     * 2.3: marks the page published (keeps the first time when it already is) or takes the mark back, and raises the
     * publish version.
     */
    public function changePublished(bool $published): void
    {
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        $this->publishedAt = $published ? ($this->publishedAt ?? new DateTimeImmutable()) : null;
        // @igor-ignore - Doctrine entity field; instance-scoped, not a shared service.
        ++$this->publishVersion;
    }

    /**
     * 2.3: the optimistic lock version of publish and unpublish.
     */
    public function getPublishVersion(): int
    {
        return $this->publishVersion;
    }
}
