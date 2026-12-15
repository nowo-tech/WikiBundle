<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi\Contract;

use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientRequest;
use SensitiveParameter;

/**
 * 2.10.0 (Beacon spec 281 FR-014): the host side of `POST <prefix>/logout` (`client_api.token_revoker`).
 *
 * Revokes the one token the request presented, and only it: never another token of the person, never another
 * family's. Idempotent (a token already revoked, expired or unknown is a no-op), committed before it returns; a
 * transient failure is thrown (never swallowed), and the client retries with the token still valid. Without a revoker
 * the logout still answers `204`, but the token stays valid until it expires (`me.features.server_logout` is false).
 */
interface WikiClientTokenRevokerInterface
{
    /**
     * @param string $bearer the token as sent after `Bearer ` (trimmed, never empty, at most 4096 bytes)
     * @param WikiClientPrincipal $principal what the resolver answered for it in this request
     * @param WikiClientRequest $request the request (no header, cookie or body)
     */
    public function revoke(#[SensitiveParameter] string $bearer, WikiClientPrincipal $principal, WikiClientRequest $request): void;
}
