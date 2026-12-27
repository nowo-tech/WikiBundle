<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use Nowo\WikiBundle\Import\Model\WikiImportReport;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.15 (Beacon spec 325): {@see WikiEvents::IMPORT_FINISHED}. Ids and counts only, never page content.
 */
final readonly class WikiImportFinishedEvent
{
    /**
     * @param WikiImportReport $report The session's report (session key, space, source, counts, issues)
     * @param WikiUserRef|null $actor The host user who ran it; null for a console job
     */
    public function __construct(
        public WikiImportReport $report,
        public ?WikiUserRef $actor = null,
    ) {
    }
}
