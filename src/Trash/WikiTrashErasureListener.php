<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Trash;

use Nowo\WikiBundle\Event\WikiCommentAuthorErasedEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Repository\WikiTrashBatchReaderInterface;
use Nowo\WikiBundle\ValueObject\WikiStoredUserRef;

/**
 * 2.4: a person's erasure ({@see WikiEvents::COMMENT_AUTHOR_ERASED}: what `wiki:comments:erase-user` and a host's own
 * erasure flow dispatch) forgets them as the one who moved pages or spaces to the trash; the trashed rows stay (they are
 * the space's content, purged by the retention) and their comments are erased like live ones by the comment erasure.
 */
final readonly class WikiTrashErasureListener
{
    public function __construct(private WikiTrashBatchReaderInterface $trash)
    {
    }

    public function onAuthorErased(WikiCommentAuthorErasedEvent $event): void
    {
        $userId = $event->userId();
        if ($userId !== null && WikiStoredUserRef::isValid($userId)) {
            // @igor-ignore - a write to the database through a stateless service (rows, not service state); nothing is kept between requests.
            $this->trash->eraseTrashedBy($userId);
        }
    }
}
