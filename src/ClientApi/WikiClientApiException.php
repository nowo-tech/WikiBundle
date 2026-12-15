<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use RuntimeException;

/**
 * 2.10.0 (client API v1): a refusal as the client sees it — `{"ok": false, "error": <code>, "request_id"}` plus `$extra`
 * fields (`field`, `module`, `code`…) and headers (`Retry-After`, `WWW-Authenticate`), the error shape of the task
 * board's and chat's client APIs. The code is a fixed snake_case word; no message, id or name of another person is ever
 * in it.
 */
final class WikiClientApiException extends RuntimeException
{
    /**
     * @param array<string, mixed> $extra
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $error,
        public readonly int $status,
        public readonly array $extra = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($error);
    }

    /** Out of reach, unknown, foreign and out-of-context ids: one answer. */
    public static function notFound(): self
    {
        return new self('not_found', 404);
    }

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return ['ok' => false, 'error' => $this->error] + $this->extra;
    }
}
