<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * 2.19: the clock of the template built-ins (`date`, `time`, `datetime`) when the host wires none: the system time.
 *
 * @internal
 */
final readonly class WikiTemplateClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
