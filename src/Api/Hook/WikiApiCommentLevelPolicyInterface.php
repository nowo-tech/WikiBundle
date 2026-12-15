<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Api\Hook;

use Nowo\WikiBundle\Api\Operation\WikiApiCommentWriteOperations;
use Nowo\WikiBundle\Api\Value\WikiApiWiki;
use Nowo\WikiBundle\Api\WikiApiPrincipal;

/**
 * 2.8: whether the token's level may start a thread or reply (`POST …/threads`, `POST …/threads/{thread}/comments`,
 * the in-process {@see WikiApiCommentWriteOperations::create()} and `reply()`).
 *
 * It answers the level step only: reach, the page, the archived wiki, `ViewComments`, the person's `Comment` (the space
 * checker and the role gate) and the audit still run around it. Resolving, editing or deleting one's own comment and
 * moderation never ask it. The default ({@see ConfiguredWikiApiCommentLevelPolicy}) follows
 * `api.read_level_comments`; set `api.hooks.comment_level` to decide per channel (`$principal->channel`: `api` for
 * REST, `mcp` for an in-process caller) or per wiki.
 */
interface WikiApiCommentLevelPolicyInterface
{
    /**
     * @param WikiApiPrincipal $principal the token (level, reach, channel, person)
     * @param WikiApiWiki $wiki the wiki of the page commented on
     *
     * @return bool false answers 403 `TOKEN_001`
     */
    public function allowsComment(WikiApiPrincipal $principal, WikiApiWiki $wiki): bool;
}
