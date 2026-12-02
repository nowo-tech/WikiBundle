<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Trash;

use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;

/**
 * 2.4 (`trash.retention_resolver`): how many days the batches of a space stay in the trash before the retention purges
 * them — per project, organisation or plan of the host. Asked for each space on every run of
 * {@see WikiTrashService::purgeExpired()} and for each row of the trash page; never memoised across requests (FrankenPHP
 * worker mode): an implementation that caches must reset itself between requests.
 *
 * Host port (REQ-ARCH-001): framework-free, a space snapshot in, a number out.
 */
interface WikiTrashRetentionInterface
{
    /**
     * @param WikiSpaceSnapshot $space the space (a trashed space included)
     *
     * @return int days, 1 to 3650 (other values are clamped to that range)
     */
    public function retentionDays(WikiSpaceSnapshot $space): int;
}
