<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import\Model;

use DateTimeImmutable;
use JsonException;
use Nowo\WikiBundle\Import\WikiImportException;
use Nowo\WikiBundle\Import\WikiImportInterface;
use Nowo\WikiBundle\Import\WikiImportRules;

use function array_values;
use function in_array;
use function json_encode;
use function strlen;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;

/**
 * 2.15 (Beacon spec 325): one page of the source: {@see WikiImportInterface::upsertPage()}.
 * The Markdown is untrusted input: it is stored exactly as a page saved in the wiki (normalised, rendered and
 * sanitised by the same path); nothing here is trusted as HTML.
 */
final readonly class WikiImportPage
{
    /** The flag that archives the page when it is created (an archived source page). */
    public const FLAG_ARCHIVED = 'archived';

    /** The flags the port understands; any other flag is ignored (and listed in the result). */
    public const FLAGS = [self::FLAG_ARCHIVED];

    /** Bytes of the meta map at most, as JSON. */
    public const MAX_META_BYTES = 4096;

    /** The largest `order` (the position column is a 32-bit integer). */
    public const MAX_ORDER = 2147483647;

    /** The cleaned title (plain text, at most 255 characters). */
    public string $title;

    /** @var list<string> */
    public array $flags;

    /**
     * @param string $externalId The page's id in the source (idempotency key, per space and source)
     * @param string $title The title (plain text)
     * @param string $markdown The body, Markdown (size: `import_export.max_document_bytes`)
     * @param string|null $parentExternalId The parent page's id in the source; null for a top-level page. A parent that
     *                                      is not imported yet is resolved by finish() (the page waits at the top level)
     * @param int $order The place among its siblings (0 to 2147483647; the source's order index, stored as the page's sort position)
     * @param DateTimeImmutable|null $createdAt When the source created it (kept as the page's creation time); null: now
     * @param DateTimeImmutable|null $updatedAt When the source last changed it (the page's and the revision's time; a
     *                                          re-import with the same or an older time changes nothing); null: now,
     *                                          and a re-import compares the content instead
     * @param WikiImportAuthor|null $author The author; null: the session's actor
     * @param list<string> $flags `archived` archives a page the import creates; others are ignored
     * @param array<string, scalar|null> $meta The source's data about the page (its URL, ids), kept with the mapping
     *                                         and given back by resolve(); at most 4096 bytes as JSON
     *
     * @throws WikiImportException `invalid_external_id`, `invalid_title`, `invalid_body`, `invalid_placement`,
     *                             `invalid_timestamp` or `invalid_meta`
     */
    public function __construct(
        public string $externalId,
        string $title,
        public string $markdown,
        public ?string $parentExternalId = null,
        public int $order = 0,
        public ?DateTimeImmutable $createdAt = null,
        public ?DateTimeImmutable $updatedAt = null,
        public ?WikiImportAuthor $author = null,
        array $flags = [],
        public array $meta = [],
    ) {
        if (!WikiImportRules::isExternalId($externalId) || ($parentExternalId !== null && !WikiImportRules::isExternalId($parentExternalId))) {
            throw new WikiImportException(WikiImportException::INVALID_EXTERNAL_ID);
        }
        if ($order < 0 || $order > self::MAX_ORDER || $parentExternalId === $externalId) {
            throw new WikiImportException(WikiImportException::INVALID_PLACEMENT);
        }
        if ($createdAt instanceof DateTimeImmutable && $updatedAt instanceof DateTimeImmutable && $createdAt > $updatedAt) {
            throw new WikiImportException(WikiImportException::INVALID_TIMESTAMP);
        }
        if (!WikiImportRules::isFlatMap($meta) || strlen(self::encodeMeta($meta)) > self::MAX_META_BYTES) {
            throw new WikiImportException(WikiImportException::INVALID_META);
        }
        $this->title = WikiImportRules::plain($title, WikiImportRules::MAX_TITLE) ?? throw new WikiImportException(WikiImportException::INVALID_TITLE);
        $this->flags = array_values($flags);
    }

    /** Whether the flag is set. */
    public function has(string $flag): bool
    {
        return in_array($flag, $this->flags, true);
    }

    /**
     * The meta map as JSON (`{}` when empty).
     *
     * @param array<mixed> $meta
     *
     * @throws WikiImportException `invalid_meta` when it cannot be encoded
     */
    public static function encodeMeta(array $meta): string
    {
        try {
            return $meta === [] ? '{}' : json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new WikiImportException(WikiImportException::INVALID_META, null, $exception);
        }
    }
}
