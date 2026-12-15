<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use LogicException;
use Nowo\WikiBundle\Api\WikiApiPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Symfony\Component\HttpFoundation\Request;

/**
 * 2.10.0 (client API v1): one authenticated client API request — the host's principal, the context it runs in and the
 * wiki API principal the existing guard and operations decide with (level `read`, `where` from the context, channel
 * `app`), for reads and comment writes alike (spec 281: the level is always `read`; comments go through the comment
 * level policy, {@see WikiClientCommentLevelPolicy}). Kept in the request attributes only (worker mode).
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
}
