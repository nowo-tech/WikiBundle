<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\WikiBundle\Template\DoctrineWikiTemplateStore;
use Nowo\WikiBundle\ValueObject\Uuid;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * 2.19 (WK-TEMPLATES, `templates.enabled`): a page template of a space: title, icon, Markdown body and an optional
 * purpose key. Never a page: no reader query touches `<prefix>_page_templates`, so no reader surface can show one.
 *
 * `slot` numbers the space's templates (`1..templates.max_per_space`, unique per space) so the cap holds under
 * concurrency without a locking read; `purpose` is unique per space (NULL is distinct on every supported platform).
 * Rows are written and read through DBAL by {@see DoctrineWikiTemplateStore}; the mapping gives the schema. Deleted
 * with its space (the purge deletes them first; the foreign key cascade is the backstop). `created_by` follows
 * `database.user_reference` and is set to NULL by the person's erasure.
 */
#[ORM\Entity]
#[ORM\Table(name: 'wiki_page_templates')]
#[ORM\UniqueConstraint(name: 'wiki_template_space_slot', columns: ['space_id', 'slot'])]
#[ORM\UniqueConstraint(name: 'wiki_template_space_purpose', columns: ['space_id', 'purpose'])]
#[ORM\Index(name: 'wiki_template_created_by', columns: ['created_by'])]
class WikiPageTemplate
{
    /** Length of the body column: MEDIUMTEXT on MySQL / MariaDB, TEXT elsewhere (the size cap is the configuration's). */
    public const BODY_LENGTH = 16777215;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 36)]
    private string $id;

    #[ORM\Column(type: 'string', length: 32, nullable: true)]
    private ?string $purpose;

    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    private ?string $icon;

    #[ORM\Column(name: 'body_markdown', type: 'text', length: self::BODY_LENGTH)]
    private string $bodyMarkdown;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $updatedAt;

    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $version = 1;

    /**
     * @param WikiSpace $space the space the template belongs to
     * @param int $slot the template's slot in the space (`1..templates.max_per_space`)
     * @param string $title the template's title
     * @param object|null $createdBy who created it (null after the person's erasure)
     */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: WikiSpace::class)]
        #[ORM\JoinColumn(name: 'space_id', nullable: false, onDelete: 'CASCADE')]
        private WikiSpace $space,
        #[ORM\Column(type: 'smallint')]
        private int $slot,
        #[ORM\Column(type: 'string', length: 255)]
        private string $title,
        string $bodyMarkdown = '',
        ?string $icon = null,
        ?string $purpose = null,
        #[ORM\ManyToOne(targetEntity: UserInterface::class)]
        #[ORM\JoinColumn(name: 'created_by', nullable: true, onDelete: 'SET NULL')]
        private ?object $createdBy = null,
    ) {
        $this->id           = Uuid::generate()->toString();
        $this->bodyMarkdown = $bodyMarkdown;
        $this->icon         = $icon;
        $this->purpose      = $purpose;
        $this->createdAt    = new DateTimeImmutable();
        $this->updatedAt    = $this->createdAt;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getSpace(): WikiSpace
    {
        return $this->space;
    }

    public function getSlot(): int
    {
        return $this->slot;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function getPurpose(): ?string
    {
        return $this->purpose;
    }

    public function getBodyMarkdown(): string
    {
        return $this->bodyMarkdown;
    }

    public function getCreatedBy(): ?object
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getVersion(): int
    {
        return $this->version;
    }
}
