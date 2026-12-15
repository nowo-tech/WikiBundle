<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * 2.10.0: a client signed out through `POST <client prefix>/logout` ({@see WikiEvents::CLIENT_API_LOGGED_OUT}). Ids
 * only: never the token, never a name.
 */
final class WikiClientLoggedOutEvent extends Event
{
    /**
     * @param string $tokenId the host's id of the token
     * @param string $userId the stored id of its person
     * @param bool $revoked whether a revoker revoked it (false: no `client_api.token_revoker`, it stays valid until it expires)
     * @param string|null $network the caller's network (`/24` IPv4, `/64` IPv6), never the address
     */
    public function __construct(
        public readonly string $tokenId,
        public readonly string $userId,
        public readonly bool $revoked,
        public readonly ?string $network,
    ) {
    }
}
