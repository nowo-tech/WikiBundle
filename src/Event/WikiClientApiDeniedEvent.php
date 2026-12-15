<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * 2.10.0 (client API v1): one refused client API request, dispatched as {@see WikiEvents::CLIENT_API_DENIED} for the
 * host's audit and its per-network throttling. Ids and codes only: never the token, a page id or text.
 */
final class WikiClientApiDeniedEvent extends Event
{
    /**
     * @param string $reason `invalid_token`, `account_inactive`, `module_forbidden`, `insufficient_scope`,
     *                       `invalid_context`, `context_required`, `context_forbidden`, `context_everything`,
     *                       `rate_limited` or `not_found`
     * @param string|null $tokenId the stable, non-secret id of the token, when it resolved
     * @param string|null $userId the person's id (the wiki's user reference id), when the token resolved
     * @param string|null $network the client's network: IPv4 `/24`, IPv6 `/64`; null when unknown
     */
    public function __construct(
        public readonly string $reason,
        public readonly ?string $tokenId,
        public readonly ?string $userId,
        public readonly ?string $network,
    ) {
    }
}
