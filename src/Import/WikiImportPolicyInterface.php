<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Import;

use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.15 (Beacon spec 325): the host's port that decides who may import into which space (`import_api.policy`). Without
 * one the bundle uses {@see DenyingWikiImportPolicy}: every import is refused. Asked on begin() and again on every
 * later call of the session (never remembered), with the actor who began it.
 */
interface WikiImportPolicyInterface
{
    /**
     * Whether the actor may import pages of the source into the space.
     *
     * @param WikiUserRef|null $actor The host user; null for a console job
     * @param WikiSpaceSnapshot $space The space (its owner scope is the tenant)
     * @param string $source The source system (`clickup`)
     */
    public function mayImport(?WikiUserRef $actor, WikiSpaceSnapshot $space, string $source): bool;
}
