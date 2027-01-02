<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.19 (WK-TEMPLATES): {@see WikiEvents::PAGE_CREATED_FROM_TEMPLATE}, after {@see WikiEvents::PAGE_CREATED} of the same
 * page. `templateKey` is the space template's id or `host:<key>`.
 */
final readonly class WikiPageCreatedFromTemplateEvent
{
    public function __construct(
        public string $pageId,
        public string $spaceId,
        public string $templateKey,
        public WikiUserRef $actorRef,
    ) {
    }
}
