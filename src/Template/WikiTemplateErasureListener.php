<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Template;

use Nowo\WikiBundle\Event\WikiCommentAuthorErasedEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\ValueObject\WikiStoredUserRef;

/**
 * 2.19 (templates.enabled, REQ-DATA-004): a person's erasure through the comment service
 * ({@see WikiEvents::COMMENT_AUTHOR_ERASED}: what `wiki:comments:erase-user` and a host's own erasure flow dispatch)
 * also unsets them as the creator of space templates (the templates stay: they belong to the space).
 *
 * @internal
 */
final readonly class WikiTemplateErasureListener
{
    public function __construct(private DoctrineWikiTemplateStore $store)
    {
    }

    public function onAuthorErased(WikiCommentAuthorErasedEvent $event): void
    {
        $userId = $event->userId();
        if ($userId !== null && WikiStoredUserRef::isValid($userId)) {
            // @igor-ignore - a write to the database through a stateless service (rows, not service state); nothing is kept between requests.
            $this->store->forgetCreator($userId);
        }
    }
}
