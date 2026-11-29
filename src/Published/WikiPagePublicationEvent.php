<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use DateTimeImmutable;
use Nowo\WikiBundle\ValueObject\WikiPageSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.3: a page was marked published (`nowo_wiki.page.published`) or the mark was taken back (`nowo_wiki.page.unpublished`),
 * dispatched after the commit — the audit trail of the publication. Snapshots only, never the entity.
 */
final readonly class WikiPagePublicationEvent
{
    /**
     * @param WikiPageSnapshot $page the page after the change
     * @param WikiPagePublication $publication its publication state after the change
     * @param WikiUserRef|null $actor who changed it (null: a trusted caller without actor)
     * @param DateTimeImmutable $at when
     */
    public function __construct(
        public WikiPageSnapshot $page,
        public WikiPagePublication $publication,
        public ?WikiUserRef $actor,
        public DateTimeImmutable $at,
    ) {
    }
}
