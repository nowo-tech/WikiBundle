<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Ui;

use DateTimeInterface;

/**
 * 2.6 (`web_ui.date_formatter`): how the trash and the version history print a date, so the host's own date format
 * (the reader's locale, 12 / 24 h and time zone) applies. The default prints `Y-m-d H:i` / `Y-m-d`.
 *
 * Called once per printed date, on every request, with the stored instant; keep no state between calls (the service
 * must work in a kept-alive kernel). The result is plain text: the templates escape it.
 */
interface WikiDateFormatterInterface
{
    /** A date and a time ("2026-12-02 17:41"). */
    public const KIND_DATETIME = 'datetime';

    /** A date only ("2026-12-02"). */
    public const KIND_DATE = 'date';

    /**
     * @param string $kind {@see self::KIND_DATETIME} or {@see self::KIND_DATE}
     *
     * @return string the text to print
     */
    public function format(DateTimeInterface $at, string $kind): string;
}
