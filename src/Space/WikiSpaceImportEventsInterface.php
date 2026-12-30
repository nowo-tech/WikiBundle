<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Space;

use Nowo\WikiBundle\Dto\WikiImportReport;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessChange;
use Nowo\WikiBundle\Interchange\WikiDocumentImporter;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.17.0: a host application that runs {@see WikiDocumentImporter} itself (its own API, a queue worker) reports the
 * import, and the same {@see WikiEvents::SPACE_ACCESS_CHANGED} event is dispatched as from the wiki and from
 * {@code wiki:import}, which report through this interface too (public service, SemVer).
 */
interface WikiSpaceImportEventsInterface
{
    /**
     * Logs and dispatches the change {@see WikiSpaceAccessChange::Imported} with the counters of the report: at once,
     * or at the end of an open wiki scope. Call it once, after the import returned — also when every document failed;
     * not for a dry run, nor when the import threw.
     *
     * @param WikiSpace $space the space the archive was imported into
     * @param object|null $actor the person (a security user or a {@see WikiUserRef}); null for a trusted call
     * @param WikiInterchangeFormat $format the format the import was asked for (it can be Auto)
     * @param WikiImportReport $report what the importer returned
     */
    public function recordImportReport(WikiSpace $space, ?object $actor, WikiInterchangeFormat $format, WikiImportReport $report): void;
}
