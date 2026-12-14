<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Space;

use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessChange;
use Nowo\WikiBundle\Event\WikiSpaceLifecycleEvent;
use Nowo\WikiBundle\Event\WikiSpacePurgedEvent;
use Nowo\WikiBundle\Event\WikiTrashEvent;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Trash\WikiTrashKind;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

use function count;

/**
 * 2.7 (WK-CREATOR-ONLY): turns the bundle's space events into {@see WikiEvents::SPACE_ACCESS_CHANGED} — rename,
 * archive, unarchive, publish, unpublish (space lifecycle), the space trash and its restore, and the purge — so one
 * listener sees every access-affecting change with its actor and its values before and after. The icon and page
 * events are not access changes. Stateless.
 */
final readonly class WikiSpaceAccessChangeSubscriber implements EventSubscriberInterface
{
    public function __construct(private WikiSpaceAccessEvents $events)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WikiEvents::SPACE_RENAMED     => 'onLifecycle',
            WikiEvents::SPACE_ARCHIVED    => 'onLifecycle',
            WikiEvents::SPACE_UNARCHIVED  => 'onLifecycle',
            WikiEvents::SPACE_PUBLISHED   => 'onLifecycle',
            WikiEvents::SPACE_UNPUBLISHED => 'onLifecycle',
            WikiEvents::PAGE_TRASHED      => 'onTrashed',
            WikiEvents::TRASH_RESTORED    => 'onRestored',
            WikiEvents::SPACE_PURGED      => 'onPurged',
        ];
    }

    public function onLifecycle(WikiSpaceLifecycleEvent $event): void
    {
        [$change, $before, $after] = match ($event->action) {
            WikiSpaceLifecycleAction::Rename    => [WikiSpaceAccessChange::Renamed, ['name' => $event->before->name, 'slug' => $event->before->slug], ['name' => $event->space->name, 'slug' => $event->space->slug]],
            WikiSpaceLifecycleAction::Archive   => [WikiSpaceAccessChange::Archived, ['archived' => false], ['archived' => true]],
            WikiSpaceLifecycleAction::Unarchive => [WikiSpaceAccessChange::Unarchived, ['archived' => true], ['archived' => false]],
            WikiSpaceLifecycleAction::Publish   => [WikiSpaceAccessChange::Published, ['published' => false], ['published' => true]],
            WikiSpaceLifecycleAction::Unpublish => [WikiSpaceAccessChange::Unpublished, ['published' => true], ['published' => false]],
            default                             => [null, [], []],
        };
        if ($change instanceof WikiSpaceAccessChange) {
            $this->events->record($change, $event->space, $event->actor, $before, $after);
        }
    }

    public function onTrashed(WikiTrashEvent $event): void
    {
        if ($event->kind === WikiTrashKind::Space) {
            $this->events->record(WikiSpaceAccessChange::Trashed, $event->spaceSnapshot(), WikiUserRefs::fromUserOrNull($event->actor), ['trashed' => false], ['trashed' => true, 'trash_batch_id' => $event->batchId, 'pages' => count($event->pageIds)]);
        }
    }

    public function onRestored(WikiTrashEvent $event): void
    {
        if ($event->kind === WikiTrashKind::Space) {
            $this->events->record(WikiSpaceAccessChange::Restored, $event->spaceSnapshot(), WikiUserRefs::fromUserOrNull($event->actor), ['trashed' => true], ['trashed' => false]);
        }
    }

    public function onPurged(WikiSpacePurgedEvent $event): void
    {
        $this->events->record(WikiSpaceAccessChange::Deleted, $event->space, $event->actor, ['exists' => true, 'name' => $event->space->name, 'slug' => $event->space->slug], ['exists' => false, 'pages' => $event->pages]);
    }
}
