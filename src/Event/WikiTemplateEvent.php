<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.19 (WK-TEMPLATES): {@see WikiEvents::TEMPLATE_CREATED}, {@see WikiEvents::TEMPLATE_UPDATED} and
 * {@see WikiEvents::TEMPLATE_DELETED}, dispatched after the write. Ids only: never the title or the body.
 */
final readonly class WikiTemplateEvent
{
    /**
     * @param string|null $sourcePageId "Save as template": the page the template was taken from
     * @param int|null $sourceRevisionNumber "Save as template": the revision that was read (a save after it is not in the template)
     */
    public function __construct(
        public string $spaceId,
        public string $templateId,
        public WikiUserRef $actorRef,
        public ?string $sourcePageId = null,
        public ?int $sourceRevisionNumber = null,
    ) {
    }
}
