<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import;

use DateTimeImmutable;
use Nowo\WikiBundle\Util\WikiPlainLabel;

use function is_scalar;
use function is_string;
use function mb_check_encoding;
use function preg_match;
use function strlen;
use function trim;

/**
 * 2.15: the input rules of the import port, shared by its value objects. Framework-free and stateless.
 *
 * @internal
 */
final class WikiImportRules
{
    /** Bytes of an external id at most (the indexed column). */
    public const MAX_EXTERNAL_ID = 191;

    /** Characters of a page title at most (the column). */
    public const MAX_TITLE = 255;

    /** Characters of a guest display name or a session label at most. */
    public const MAX_NAME = 120;

    /** Whether the source is a slug: `clickup`, `notion`, `other_wiki`. */
    public static function isSource(string $source): bool
    {
        return preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $source) === 1;
    }

    /** Whether the session key is `^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$`. */
    public static function isSessionKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/', $key) === 1;
    }

    /**
     * Whether the external id is 1 to 191 bytes of UTF-8, without control or format characters and without whitespace at
     * its edges (it is compared byte for byte).
     */
    public static function isExternalId(string $externalId): bool
    {
        return $externalId !== ''
            && strlen($externalId) <= self::MAX_EXTERNAL_ID
            && mb_check_encoding($externalId, 'UTF-8')
            && trim($externalId) === $externalId
            && preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $externalId) === 0;
    }

    /**
     * One line of plain text, at most `$max` characters; null when nothing is left.
     */
    public static function plain(?string $value, int $max): ?string
    {
        return WikiPlainLabel::normalize($value, $max);
    }

    /**
     * Whether a source timestamp is plausible: not before 1970 and not more than five minutes in the future.
     */
    public static function isPlausible(DateTimeImmutable $at, DateTimeImmutable $now): bool
    {
        return $at->getTimestamp() >= 0 && $at->getTimestamp() <= $now->getTimestamp() + 300;
    }

    /**
     * Whether every key of the meta map is a string and every value a scalar or null.
     *
     * @param array<mixed> $meta
     */
    public static function isFlatMap(array $meta): bool
    {
        foreach ($meta as $key => $value) {
            if (!is_string($key) || $value !== null && !is_scalar($value)) {
                return false;
            }
        }

        return true;
    }
}
