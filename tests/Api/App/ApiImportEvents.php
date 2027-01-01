<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\App;

use Nowo\WikiBundle\Dto\WikiImportReport;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Space\WikiSpaceImportEventsInterface;

/**
 * 2.17.0: a host's decorator of the import events; it hears every import, whoever runs it.
 */
final class ApiImportEvents implements WikiSpaceImportEventsInterface
{
    /** @var list<array{string, string, int, int}> space slug, format, created and failed */
    public static array $heard = [];

    public function __construct(private readonly WikiSpaceImportEventsInterface $inner)
    {
    }

    public function recordImportReport(WikiSpace $space, ?object $actor, WikiInterchangeFormat $format, WikiImportReport $report): void
    {
        self::$heard[] = [$space->getSlug(), $format->value, $report->created, $report->failed];
        $this->inner->recordImportReport($space, $actor, $format, $report);
    }
}
