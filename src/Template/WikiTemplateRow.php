<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use DateTimeImmutable;
use DateTimeInterface;

use function is_numeric;
use function is_string;

/**
 * 2.19 (WK-TEMPLATES): one row of `<prefix>_page_templates` as {@see DoctrineWikiTemplateStore} reads it.
 *
 * @internal
 */
final readonly class WikiTemplateRow
{
    public function __construct(
        public string $id,
        public string $spaceId,
        public int $slot,
        public ?string $purpose,
        public string $title,
        public ?string $icon,
        public string $bodyMarkdown,
        public ?string $createdBy,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public int $version,
    ) {
    }

    /**
     * @param array<string, mixed> $row a DBAL row of the table
     */
    public static function fromRow(array $row): self
    {
        $createdBy = $row['created_by'] ?? null;

        return new self(
            (string) $row['id'],
            (string) $row['space_id'],
            is_numeric($row['slot']) ? (int) $row['slot'] : 0,
            is_string($row['purpose'] ?? null) ? $row['purpose'] : null,
            (string) $row['title'],
            is_string($row['icon'] ?? null) ? $row['icon'] : null,
            (string) $row['body_markdown'],
            is_string($createdBy) || is_numeric($createdBy) ? (string) $createdBy : null,
            self::date($row['created_at'] ?? null),
            self::date($row['updated_at'] ?? null),
            is_numeric($row['version']) ? (int) $row['version'] : 1,
        );
    }

    /** The summary of the row. */
    public function summary(): WikiTemplateSummary
    {
        return new WikiTemplateSummary($this->id, WikiTemplateSummary::SOURCE_SPACE, $this->title, $this->icon, $this->purpose, null, $this->version, $this->updatedAt->format(DateTimeInterface::ATOM));
    }

    private static function date(mixed $value): DateTimeImmutable
    {
        return is_string($value) && ($date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value)) instanceof DateTimeImmutable
            ? $date
            : new DateTimeImmutable('@0');
    }
}
