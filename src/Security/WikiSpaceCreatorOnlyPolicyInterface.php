<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Security;

use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.7 (WK-CREATOR-ONLY): the creator-only rule by space id, for the host's own surfaces (public service, SemVer;
 * framework-free). A creator-only space exists for its creator only: ask it before a host surface names, counts,
 * links, opens, notifies about or exports a space — header search, chat references, MCP tools, the trash pages, mail.
 * With a {@see WikiSpaceSnapshot} in hand, {@see self::isSnapshotVisibleTo()} answers the same without a query.
 * In Symfony security, the `NOWO_WIKI_SPACE_VISIBLE` voter ({@see WikiCreatorOnlyVoter}) answers it too.
 *
 * It answers the creator-only rule only: a space it lets the viewer see still needs the host's own access rules.
 * Deny by default: an unknown space, a viewer without an id, a viewer whose class `nowo_wiki.user_class` /
 * `accepted_user_classes` does not accept (another class with the same id is not the creator, audit ZJO-1), or a
 * creator-only space without a known creator is not visible. Stateless (read on every call).
 */
interface WikiSpaceCreatorOnlyPolicyInterface
{
    /**
     * Whether the creator-only rule lets the viewer see the space.
     *
     * @param WikiUserRef|null $viewer the person; null for nobody (refused on a creator-only space)
     * @param string $spaceId the space id, exactly as stored
     *
     * @return bool false for an unknown space, or a creator-only space of someone else
     */
    public function isVisibleTo(?WikiUserRef $viewer, string $spaceId): bool;

    /**
     * The same rule on a snapshot the host already holds (no query).
     *
     * @param WikiUserRef|null $viewer the person; null for nobody
     * @param WikiSpaceSnapshot $space the space
     */
    public function isSnapshotVisibleTo(?WikiUserRef $viewer, WikiSpaceSnapshot $space): bool;

    /**
     * The asked spaces the creator-only rule lets the viewer see, in the order asked (unknown ids are left out). One
     * query per 500 ids.
     *
     * @param WikiUserRef|null $viewer the person; null for nobody
     * @param list<string> $spaceIds the spaces
     *
     * @return list<string>
     */
    public function visibleSpaceIds(?WikiUserRef $viewer, array $spaceIds): array;
}
