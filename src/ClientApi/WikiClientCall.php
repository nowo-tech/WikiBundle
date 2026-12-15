<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use LogicException;
use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Api\WikiApiPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Symfony\Component\HttpFoundation\Request;

/**
 * 2.10.0 (client API v1): one authenticated client API request — the host's principal, the context it runs in and the
 * wiki API principal the existing guard and operations decide with (level `read`, `where` from the context, channel
 * `app`). Kept in the request attributes only (worker mode).
 */
final readonly class WikiClientCall
{
    /** Request attribute of the call. */
    public const ATTRIBUTE = '_nowo_wiki_client_call';

    /** The write channel of the client API (`WikiWriteProvenance::CHANNELS`, the audit event's principal). */
    public const CHANNEL = 'app';

    public function __construct(
        public WikiClientPrincipal $client,
        public WikiApiPrincipal $principal,
        public string $contextKey,
    ) {
    }

    public static function of(Request $request): self
    {
        $call = $request->attributes->get(self::ATTRIBUTE);

        return $call instanceof self ? $call : throw new LogicException('Not an authenticated wiki client API request.');
    }

    /**
     * The principal the comment operations run with: the same person, token, *where* and channel at level `edit`, because
     * the wiki API's level table ties `Comment` to `edit`. Only the client API's comment writes use it, after the
     * `wiki:comment` scope was checked and after the page was found with the read principal; every answer is read again
     * with the read principal (the page source never leaves through it).
     */
    public function commentPrincipal(): WikiApiPrincipal
    {
        return WikiApiPrincipal::of($this->principal->userRef(), WikiApiLevel::Edit, $this->principal->where, $this->principal->tokenId, $this->principal->tokenName, self::CHANNEL);
    }
}
