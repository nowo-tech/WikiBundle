<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import;

use RuntimeException;
use Throwable;

/**
 * 2.15 (Beacon spec 325): a refusal of the import port ({@see WikiImportInterface}), with a stable reason. Nothing of
 * the refused call is written. `conflict` is the REQ-RUNTIME-003 `CONFLICT_001` case (a lock wait, deadlock or
 * duplicate key that survived the retry): the host retries the same call after {@see self::$retryAfterSeconds}; every
 * call is idempotent, so a retry never duplicates anything.
 */
final class WikiImportException extends RuntimeException
{
    /** `import_api.enabled` is off. */
    public const IMPORT_DISABLED = 'import_disabled';

    /** The host's {@see WikiImportPolicyInterface} refused (or none is configured), or the space is creator-only and the actor is not its creator. */
    public const IMPORT_FORBIDDEN = 'import_forbidden';

    /** No space has exactly that id. */
    public const SPACE_NOT_FOUND = 'space_not_found';

    /** The space is archived, in the trash or being purged: read-only. */
    public const SPACE_READ_ONLY = 'space_read_only';

    /** The source is not a slug (`^[a-z][a-z0-9_-]{0,31}$`). */
    public const INVALID_SOURCE = 'invalid_source';

    /** An external id is empty, longer than 191 bytes, not UTF-8 or has control characters or edge whitespace. */
    public const INVALID_EXTERNAL_ID = 'invalid_external_id';

    /** The session key is not `^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$`. */
    public const INVALID_SESSION = 'invalid_session';

    /** The title is empty once cleaned (plain text, at most 255 characters). */
    public const INVALID_TITLE = 'invalid_title';

    /** A guest author without a display name. */
    public const INVALID_NAME = 'invalid_name';

    /** The Markdown is larger than `import_export.max_document_bytes`, or not valid UTF-8. */
    public const INVALID_BODY = 'invalid_body';

    /** `createdAt` is after `updatedAt`, or a timestamp is in the future or before 1970. */
    public const INVALID_TIMESTAMP = 'invalid_timestamp';

    /** The order is negative, or the page names itself as its parent. */
    public const INVALID_PLACEMENT = 'invalid_placement';

    /** The meta map has a non-string key, a value that is not a scalar or null, or is larger than 4096 bytes as JSON. */
    public const INVALID_META = 'invalid_meta';

    /** attachFile() for a page that was not imported (or not into this space from this source). */
    public const UNKNOWN_PAGE = 'unknown_page';

    /** attachFile() with `attachments.enabled: false`. */
    public const ATTACHMENTS_DISABLED = 'attachments_disabled';

    /** The file was refused by the attachment rules ({@see self::$hostReason}: the attachment refusal, e.g. `too_large`, `scanner`). */
    public const FILE_REJECTED = 'file_rejected';

    /** attachFile() with a path that is a stream URL (`://`) or not a regular local file (audit ZQS-n2). */
    public const INVALID_PATH = 'invalid_path';

    /** A lock wait, deadlock or duplicate key that survived the retry, or met inside a transaction the host holds. */
    public const CONFLICT = 'conflict';

    /** The REQ-RUNTIME-003 code of {@see self::CONFLICT}. */
    public const CONFLICT_CODE = 'CONFLICT_001';

    /**
     * @param string $reason One of the constants
     * @param int|null $retryAfterSeconds For `conflict`: when to try again; null otherwise
     * @param Throwable|null $previous The cause
     * @param string|null $hostReason For `file_rejected`: the attachment refusal reason; null otherwise
     */
    public function __construct(
        public readonly string $reason,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
        public readonly ?string $hostReason = null,
    ) {
        parent::__construct('Wiki import refused: ' . $reason . ($reason === self::CONFLICT ? ' (' . self::CONFLICT_CODE . ')' : '') . ($hostReason !== null ? ' (' . $hostReason . ')' : ''), 0, $previous);
    }

    /**
     * The refusal as JSON-ready details for a host's own API or UI: always `reason`; `retryAfterSeconds` and
     * `hostReason` only when set.
     *
     * @return array{reason: string, retryAfterSeconds?: int, hostReason?: string}
     */
    public function details(): array
    {
        $details = ['reason' => $this->reason];
        if ($this->retryAfterSeconds !== null) {
            $details['retryAfterSeconds'] = $this->retryAfterSeconds;
        }
        if ($this->hostReason !== null) {
            $details['hostReason'] = $this->hostReason;
        }

        return $details;
    }
}
