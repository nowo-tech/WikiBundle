<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use Nowo\WikiBundle\Api\Hook\WikiApiCommentLevelPolicyInterface;
use Nowo\WikiBundle\Api\Value\WikiApiWiki;
use Nowo\WikiBundle\Api\WikiApiPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * 2.10.0 (Beacon spec 281, owner decision): the comment level step of the client API. Its principal is always level
 * `read`; this policy lets that principal start a thread, reply, and edit or delete its own comment without the host
 * turning `api.read_level_comments` on for every token.
 *
 * Only the principal of the current client API call qualifies — the very object {@see WikiClientCall} built for this
 * request (compared by identity, so another caller cannot claim it by naming the channel `app`), with `wiki:comment`.
 * Every other principal goes to the host's policy (`api.hooks.comment_level`, or `api.read_level_comments`) unchanged.
 * It answers the level step only: reach, the archived wiki, `ViewComments` and the person's `Comment` still run around
 * it, and resolving, moderation, page writes and the page source never ask it.
 *
 * Stateless: the call is read from the current request.
 */
final readonly class WikiClientCommentLevelPolicy implements WikiApiCommentLevelPolicyInterface
{
    public function __construct(
        private WikiApiCommentLevelPolicyInterface $inner,
        private RequestStack $requests,
    ) {
    }

    public function allowsComment(WikiApiPrincipal $principal, WikiApiWiki $wiki): bool
    {
        $call = $this->requests->getCurrentRequest()?->attributes->get(WikiClientCall::ATTRIBUTE);
        if ($call instanceof WikiClientCall && $call->principal === $principal) {
            return $call->client->hasScope(WikiClientPrincipal::SCOPE_COMMENT);
        }

        return $this->inner->allowsComment($principal, $wiki);
    }
}
