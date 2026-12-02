<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Trash;

use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;

/**
 * 2.4: the default retention resolver — `trash.retention_days` for every space. Stateless.
 */
final readonly class WikiConfiguredTrashRetention implements WikiTrashRetentionInterface
{
    public function __construct(private int $days = 30)
    {
    }

    public function retentionDays(WikiSpaceSnapshot $space): int
    {
        return $this->days;
    }
}
