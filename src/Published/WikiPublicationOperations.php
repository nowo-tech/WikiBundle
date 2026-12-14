<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use DateTimeImmutable;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessCheckEvent;
use Nowo\WikiBundle\Event\WikiSpaceLifecycleEvent;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Service\WikiEventDeferral;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Space\WikiSpaceAccessDeniedException;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleAction;
use Nowo\WikiBundle\Space\WikiSpaceNotFoundException;
use Nowo\WikiBundle\Space\WikiSpaceStateException;
use Nowo\WikiBundle\Space\WikiSpaceVersionConflictException;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * 2.3: {@see WikiPublicationOperationsInterface} on the wiki's transaction runner, with the access rule of the space
 * lifecycle (`View` to know the space exists, then `Manage`, overridable by `nowo_wiki.space.access_check`). Stateless:
 * one instance serves every request of a long-running worker (kernel reset off).
 */
final readonly class WikiPublicationOperations implements WikiPublicationOperationsInterface
{
    public function __construct(
        private WikiTransactionRunner $runner,
        private WikiSpaceRepositoryInterface $spaces,
        private WikiPageRepositoryInterface $pages,
        private WikiSpaceAccessCheckerInterface $checker,
        private EventDispatcherInterface $dispatcher,
        private ?WikiEventDeferral $deferral = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function publishSpace(string $spaceId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiSpaceSnapshot
    {
        return $this->changeSpace($spaceId, true, $actor, $expectedVersion);
    }

    public function unpublishSpace(string $spaceId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiSpaceSnapshot
    {
        return $this->changeSpace($spaceId, false, $actor, $expectedVersion);
    }

    public function publishPage(string $pageId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiPagePublication
    {
        return $this->changePage($pageId, true, $actor, $expectedVersion);
    }

    public function unpublishPage(string $pageId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiPagePublication
    {
        return $this->changePage($pageId, false, $actor, $expectedVersion);
    }

    public function pagePublication(string $pageId): WikiPagePublication
    {
        return $this->publication($this->page($pageId));
    }

    private function changeSpace(string $spaceId, bool $published, ?WikiUserRef $actor, ?int $expectedVersion): WikiSpaceSnapshot
    {
        $action = $published ? WikiSpaceLifecycleAction::Publish : WikiSpaceLifecycleAction::Unpublish;
        $space  = $this->spaces->findById($spaceId);
        if (!$space instanceof WikiSpace || $space->getId() !== $spaceId) {
            throw new WikiSpaceNotFoundException();
        }
        $this->authorize($space, $actor, $action);

        // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
        [$before, $after] = $this->runner->run(function () use ($space, $published, $expectedVersion, $action): array {
            if (!$this->runner->lockEntity($space)) {
                throw new WikiSpaceNotFoundException();
            }
            // 2.4 (audit ZHB-I-2): nothing but a restore or a purge while the space is in the trash.
            if ($space->isTrashed()) {
                throw new WikiSpaceStateException(WikiSpaceStateException::TRASHED, $action);
            }
            if ($published && $space->getPurgeStartedAt() instanceof DateTimeImmutable) {
                throw new WikiSpaceStateException(WikiSpaceStateException::PURGING, $action);
            }
            if ($published && $space->isArchived()) {
                throw new WikiSpaceStateException(WikiSpaceStateException::ARCHIVED, $action);
            }
            // 2.7: a creator-only space is never public.
            if ($published && $space->isCreatorOnly()) {
                throw new WikiSpaceStateException(WikiSpaceStateException::CREATOR_ONLY, $action);
            }
            $before = WikiSnapshots::space($space);
            if ($space->isPublished() === $published) {
                return [$before, null]; // already so: a repeated call writes nothing
            }
            if ($expectedVersion !== null && $space->getVersion() !== $expectedVersion) {
                throw new WikiSpaceVersionConflictException($expectedVersion, $space->getVersion());
            }
            $space->changePublished($published);
            $space->bumpVersion();

            return [$before, WikiSnapshots::space($space)];
        });
        if (!$after instanceof WikiSpaceSnapshot) {
            return $before;
        }
        $this->logger->info('Wiki space publication changed.', ['bundle' => 'nowo_wiki', 'action' => 'space_' . $action->value, 'space_id' => $after->id, 'version' => $after->version]);
        $this->dispatch(new WikiSpaceLifecycleEvent($action, $after, $before, $actor, new DateTimeImmutable()), $published ? WikiEvents::SPACE_PUBLISHED : WikiEvents::SPACE_UNPUBLISHED);

        return $after;
    }

    private function changePage(string $pageId, bool $published, ?WikiUserRef $actor, ?int $expectedVersion): WikiPagePublication
    {
        $action = $published ? WikiSpaceLifecycleAction::PublishPage : WikiSpaceLifecycleAction::UnpublishPage;
        $page   = $this->page($pageId);
        $this->authorize($page->getSpace(), $actor, $action);

        // @igor-ignore - The closure runs at once inside the unit of work and is not kept: the runner holds no state.
        $changed = $this->runner->run(function () use ($page, $published, $expectedVersion, $action): bool {
            // The space row first (the order of the tree's writes), read again under its lock, then the page row.
            $space = $page->getSpace();
            if (!$this->runner->lockEntity($space) || !$this->runner->lockEntity($page)) {
                throw new WikiPageNotFoundException('Page not found.');
            }
            if ($space->isTrashed()) {
                throw new WikiSpaceStateException(WikiSpaceStateException::TRASHED, $action);
            }
            if ($published && ($space->isArchived() || $space->getPurgeStartedAt() instanceof DateTimeImmutable)) {
                throw new WikiSpaceStateException($space->isArchived() ? WikiSpaceStateException::ARCHIVED : WikiSpaceStateException::PURGING, $action);
            }
            if ($published && $space->isCreatorOnly()) {
                throw new WikiSpaceStateException(WikiSpaceStateException::CREATOR_ONLY, $action);
            }
            if ($page->isPublished() === $published) {
                return false;
            }
            if ($expectedVersion !== null && $page->getPublishVersion() !== $expectedVersion) {
                throw new WikiPublishVersionConflictException($expectedVersion, $page->getPublishVersion());
            }
            $page->changePublished($published);

            return true;
        });
        $publication = $this->publication($page);
        if ($changed) {
            $this->logger->info('Wiki page publication changed.', ['bundle' => 'nowo_wiki', 'action' => 'page_' . ($published ? 'publish' : 'unpublish'), 'page_id' => $page->getId(), 'space_id' => $publication->spaceId, 'version' => $publication->version]);
            $this->dispatch(new WikiPagePublicationEvent(WikiSnapshots::page($page), $publication, $actor, new DateTimeImmutable()), $published ? WikiEvents::PAGE_PUBLISHED : WikiEvents::PAGE_UNPUBLISHED);
        }

        return $publication;
    }

    /** @throws WikiPageNotFoundException */
    private function page(string $pageId): WikiPage
    {
        $page = $this->pages->findById($pageId);
        if (!$page instanceof WikiPage || $page->getId() !== $pageId) {
            throw new WikiPageNotFoundException('Page not found.');
        }

        return $page;
    }

    /**
     * `View` on the space (else "not found"), then `Manage` through the checker, overridable by a
     * {@see WikiEvents::SPACE_ACCESS_CHECK} listener. Without an actor: a trusted caller, no check.
     *
     * @throws WikiSpaceAccessDeniedException|WikiSpaceNotFoundException
     */
    private function authorize(WikiSpace $space, ?WikiUserRef $actor, WikiSpaceLifecycleAction $action): void
    {
        if (!$actor instanceof WikiUserRef) {
            return;
        }
        $user = WikiUserRefs::securityUser($actor);
        if (!$this->checker->isGranted($user, WikiAction::View, $space)) {
            throw new WikiSpaceNotFoundException();
        }
        $event = new WikiSpaceAccessCheckEvent($action, WikiSnapshots::space($space), $actor, $this->checker->isGranted($user, WikiAction::Manage, $space));
        $this->dispatcher->dispatch($event, WikiEvents::SPACE_ACCESS_CHECK);
        if (!$event->isGranted()) {
            throw new WikiSpaceAccessDeniedException($action);
        }
    }

    private function publication(WikiPage $page): WikiPagePublication
    {
        return new WikiPagePublication($page->getId(), $page->getSpace()->getId(), $page->getPublishedAt(), $page->getPublishVersion(), WikiPublishedPages::isPublic($page));
    }

    private function dispatch(object $event, string $name): void
    {
        if ($this->deferral instanceof WikiEventDeferral) {
            $this->deferral->dispatch($this->dispatcher, $event, $name);

            return;
        }
        $this->dispatcher->dispatch($event, $name);
    }
}
