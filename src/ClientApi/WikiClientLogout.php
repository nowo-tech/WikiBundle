<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use LogicException;
use Nowo\WikiBundle\Api\Hook\WikiApiIdempotencyStoreInterface;
use Nowo\WikiBundle\Api\Security\WikiApiIdempotencyListener;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientTokenRevokerInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientRequest;
use Nowo\WikiBundle\ClientApi\Security\WikiClientAuthenticator;
use Nowo\WikiBundle\Event\WikiClientLoggedOutEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * 2.10.0 (Beacon spec 281 FR-014): `POST <prefix>/logout`. The host's revoker revokes the presented token, and only it,
 * the idempotency store forgets that token's kept answers, then {@see WikiEvents::CLIENT_API_LOGGED_OUT} is dispatched; the answer is always `204` with no body. Without a revoker
 * nothing is revoked: the token stays valid until it expires (`me.features.server_logout` false).
 *
 * Stateless: the principal and the token are read from this request only.
 */
final readonly class WikiClientLogout
{
    public function __construct(
        private ?WikiClientTokenRevokerInterface $revoker = null,
        private ?WikiApiIdempotencyStoreInterface $idempotency = null,
        private ?EventDispatcherInterface $events = null,
    ) {
    }

    /**
     * @throws LogicException without the client API's firewall in front of the route (a host error: 500)
     */
    public function signOut(Request $request): Response
    {
        $principal = $request->attributes->get(WikiClientAuthenticator::ATTRIBUTE);
        $bearer    = WikiClientAuthenticator::bearer($request);
        if (!$principal instanceof WikiClientPrincipal || $bearer === null) {
            throw new LogicException('The wiki client API logout needs the client API firewall (nowo_wiki.client_api.authenticator).');
        }
        // A failure propagates (500, or 409 on a lock conflict): the token is still valid and the client retries.
        if ($this->revoker instanceof WikiClientTokenRevokerInterface) {
            $this->revoker->revoke($bearer, $principal, new WikiClientRequest($request->getClientIp(), null, $request->getPathInfo(), $request->getMethod()));
            // The token's kept write answers go with it (a retry of the logout forgets again: idempotent).
            $this->idempotency?->forget(WikiApiIdempotencyListener::scopeOfToken($principal->tokenId));
        }
        $this->events?->dispatch(new WikiClientLoggedOutEvent($principal->tokenId, (string) $principal->user->id, $this->revoker instanceof WikiClientTokenRevokerInterface, WikiClientAuthenticator::network($request->getClientIp())), WikiEvents::CLIENT_API_LOGGED_OUT);

        return WikiClientAuthenticator::signedOut();
    }
}
