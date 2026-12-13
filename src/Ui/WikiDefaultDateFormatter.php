<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Ui;

use DateTimeInterface;

/**
 * The default {@see WikiDateFormatterInterface}: ISO-like, the format the pages printed before 2.6.
 */
final readonly class WikiDefaultDateFormatter implements WikiDateFormatterInterface
{
    public function format(DateTimeInterface $at, string $kind): string
    {
        return $at->format($kind === self::KIND_DATE ? 'Y-m-d' : 'Y-m-d H:i');
    }
}
