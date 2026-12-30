<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\CreatorOnly;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\WikiBundle\Dto\WikiImportReport;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessChange;
use Nowo\WikiBundle\Event\WikiSpaceAccessChangedEvent;
use Nowo\WikiBundle\Event\WikiSpaceLifecycleEvent;
use Nowo\WikiBundle\Event\WikiSpacePurgedEvent;
use Nowo\WikiBundle\Event\WikiTrashEvent;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Service\WikiEventDeferral;
use Nowo\WikiBundle\Space\WikiSpaceAccessChangeSubscriber;
use Nowo\WikiBundle\Space\WikiSpaceAccessEvents;
use Nowo\WikiBundle\Space\WikiSpaceAccessEventsInterface;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleAction;
use Nowo\WikiBundle\Space\WikiSpaceNotFoundException;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Trash\WikiTrashKind;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function array_fill_keys;
use function array_map;
use function get_class_methods;
use function range;
use function str_pad;
use function str_repeat;
use function strlen;

/**
 * 2.7: every access-affecting change reaches `nowo_wiki.space.access_changed` with the actor, the space id and the
 * values before and after — the host's grant changes, the bundle's own changes and the space events it translates —
 * and is logged with ids only.
 */
final class WikiSpaceAccessEventsTest extends TestCase
{
    private EventDispatcher $dispatcher;

    private RecordingLogger $logger;

    private WikiSpace $space;

    /** @var list<WikiSpaceAccessChangedEvent> */
    private array $heard = [];

    private WikiSpaceAccessEvents $events;

    protected function setUp(): void
    {
        $this->dispatcher = new EventDispatcher();
        $this->logger     = new RecordingLogger();
        $this->space      = new WikiSpace('ops', 'Ops', WikiSpaceOwnerScope::Team, 'org');
        $this->dispatcher->addListener(WikiEvents::SPACE_ACCESS_CHANGED, function (WikiSpaceAccessChangedEvent $event): void {
            $this->heard[] = $event;
        });
        $space      = $this->space;
        $repository = $this->createStub(WikiSpaceRepositoryInterface::class);
        $repository->method('findById')->willReturnCallback(static fn (string $id): ?WikiSpace => $id === $space->getId() || $id === strtoupper($space->getId()) ? $space : null);
        $this->events = new WikiSpaceAccessEvents($repository, $this->dispatcher, new WikiEventDeferral(), $this->logger);
        $this->dispatcher->addSubscriber(new WikiSpaceAccessChangeSubscriber($this->events));
    }

    public function testTheHostReportsItsGrantChanges(): void
    {
        $actor = WikiUserRef::ofId(TestUser::class, 'u-admin');
        $this->events->recordGrantChange(WikiSpaceAccessChange::GrantAdded, $this->space->getId(), $actor, [], ['subject' => 'user:42', 'level' => 'read', 'inherited' => false, 'weight' => 1, 'note' => null]);

        self::assertCount(1, $this->heard);
        $event = $this->heard[0];
        self::assertSame(WikiSpaceAccessChange::GrantAdded, $event->change);
        self::assertSame($this->space->getId(), $event->spaceId);
        self::assertSame('u-admin', $event->actorId());
        self::assertSame([], $event->before);
        self::assertSame('user:42', $event->after['subject']);
        self::assertSame($this->space->getId(), $event->space?->id);
        self::assertSame(['info: Wiki space access changed.'], $this->logger->lines());
        self::assertSame(['bundle' => 'nowo_wiki', 'action' => 'space_access_changed', 'change' => 'grant_added', 'space_id' => $this->space->getId(), 'actor_id' => 'u-admin'], $this->logger->records[0]['context']);
    }

    public function testAGrantChangeIsCheckedBeforeAnythingIsDispatched(): void
    {
        foreach ([
            static fn (WikiSpaceAccessEvents $e, string $id) => $e->recordGrantChange(WikiSpaceAccessChange::Renamed, $id, null, [], []),
            static fn (WikiSpaceAccessEvents $e, string $id) => $e->recordGrantChange(WikiSpaceAccessChange::GrantRemoved, $id, null, ['subject' => ['nested']], []),
            static fn (WikiSpaceAccessEvents $e, string $id) => $e->recordGrantChange(WikiSpaceAccessChange::GrantChanged, $id, null, [], ['level' => new stdClass()]),
            // Audit ZJO-4: bounded values.
            static fn (WikiSpaceAccessEvents $e, string $id) => $e->recordGrantChange(WikiSpaceAccessChange::GrantAdded, $id, null, [], array_fill_keys(array_map(static fn (int $i): string => 'k' . $i, range(1, 33)), 'x')),
            static fn (WikiSpaceAccessEvents $e, string $id) => $e->recordGrantChange(WikiSpaceAccessChange::GrantAdded, $id, null, [], [str_repeat('k', 65) => 'x']),
            static fn (WikiSpaceAccessEvents $e, string $id) => $e->recordGrantChange(WikiSpaceAccessChange::GrantAdded, $id, null, [], ['' => 'x']),
            static fn (WikiSpaceAccessEvents $e, string $id) => $e->recordGrantChange(WikiSpaceAccessChange::GrantAdded, $id, null, [], [0 => 'x']),
            static fn (WikiSpaceAccessEvents $e, string $id) => $e->recordGrantChange(WikiSpaceAccessChange::GrantAdded, $id, null, [], ['subject' => str_repeat('x', 1025)]),
        ] as $call) {
            try {
                $call($this->events, $this->space->getId());
                self::fail('An invalid grant change was dispatched.');
            } catch (InvalidArgumentException) {
            }
        }
        foreach (['missing', strtoupper($this->space->getId())] as $id) {
            try {
                $this->events->recordGrantChange(WikiSpaceAccessChange::GrantRemoved, $id, null, ['subject' => 'user:42'], []);
                self::fail('A grant change of an unknown space was dispatched.');
            } catch (WikiSpaceNotFoundException) {
            }
        }
        self::assertSame([], $this->heard);
    }

    public function testGrantValuesAtTheLimitsAreAccepted(): void
    {
        $values = array_fill_keys(array_map(static fn (int $i): string => str_pad('k' . $i, 64, 'x'), range(1, 32)), str_repeat('v', 1024));
        $this->events->recordGrantChange(WikiSpaceAccessChange::GrantChanged, $this->space->getId(), null, $values, $values);

        self::assertCount(1, $this->heard);
        self::assertCount(32, $this->heard[0]->after);
    }

    public function testImportAndExportAreReported(): void
    {
        $this->events->recordImport($this->space, new TestUser('u-1', 'one'), 'outline', 3, 1, 2);
        $this->events->recordExport($this->space, WikiUserRef::ofId(TestUser::class, 'u-2'), 'notion', 7);
        $this->events->recordExport($this->space, null, 'outline', 0);

        self::assertSame([WikiSpaceAccessChange::Imported, WikiSpaceAccessChange::Exported, WikiSpaceAccessChange::Exported], array_map(static fn (WikiSpaceAccessChangedEvent $e): WikiSpaceAccessChange => $e->change, $this->heard));
        self::assertSame(['format' => 'outline', 'created' => 3, 'updated' => 1, 'skipped' => 2, 'failed' => 0], $this->heard[0]->after);
        self::assertSame('u-1', $this->heard[0]->actorId());
        self::assertSame(['format' => 'notion', 'pages' => 7], $this->heard[1]->after);
        self::assertSame('u-2', $this->heard[1]->actorId());
        self::assertNull($this->heard[2]->actor);
    }

    /** 2.17.0: the report of the importer, with the documents that failed; an import where all failed is heard too. */
    public function testTheReportOfAnImportIsReported(): void
    {
        $this->events->recordImportReport($this->space, new TestUser('u-1', 'one'), WikiInterchangeFormat::Auto, new WikiImportReport(3, 1, 2, 4));
        $this->events->recordImportReport($this->space, null, WikiInterchangeFormat::Notion, new WikiImportReport(failed: 5));
        $this->events->recordImportReport($this->space, null, WikiInterchangeFormat::Outline, new WikiImportReport());

        self::assertSame(['format' => 'auto', 'created' => 3, 'updated' => 1, 'skipped' => 2, 'failed' => 4], $this->heard[0]->after);
        self::assertSame(WikiSpaceAccessChange::Imported, $this->heard[0]->change);
        self::assertSame([], $this->heard[0]->before);
        self::assertSame('u-1', $this->heard[0]->actorId());
        self::assertSame(['format' => 'notion', 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 5], $this->heard[1]->after);
        self::assertNull($this->heard[1]->actor);
        self::assertSame(['format' => 'outline', 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0], $this->heard[2]->after);
    }

    /** 2.17.0: no new method on the interface host applications implement. */
    public function testTheInterfaceOfTheGrantChangesIsUnchanged(): void
    {
        self::assertSame(['recordGrantChange'], get_class_methods(WikiSpaceAccessEventsInterface::class));
    }

    public function testInsideAWikiScopeTheImportWaitsForTheEnd(): void
    {
        $deferral = new WikiEventDeferral();
        $events   = new WikiSpaceAccessEvents($this->createStub(WikiSpaceRepositoryInterface::class), $this->dispatcher, $deferral);
        $deferral->run(function () use ($events): void {
            $events->recordImportReport($this->space, null, WikiInterchangeFormat::Outline, new WikiImportReport(1));
            self::assertSame([], $this->heard);
        });

        self::assertCount(1, $this->heard);
    }

    public function testAnOwnerRecoveryIsAWarning(): void
    {
        $this->events->record(WikiSpaceAccessChange::OwnerRecovered, WikiSnapshots::space($this->space), null, ['creator_id' => null], ['creator_id' => 'u-9', 'reason' => 'left']);

        self::assertSame(['warning: Wiki space owner recovered by the operator.'], $this->logger->lines());
        self::assertSame(['u-9', 'left'], [$this->logger->records[0]['context']['creator_id_after'], $this->logger->records[0]['context']['reason']]);
        self::assertNull($this->logger->records[0]['context']['creator_id_before']);
        // The log keeps at most 500 characters of a reason (the service already refuses longer ones).
        $this->events->record(WikiSpaceAccessChange::OwnerRecovered, WikiSnapshots::space($this->space), null, [], ['creator_id' => 'u-9', 'reason' => str_repeat('r', 600)]);
        self::assertSame(500, strlen((string) $this->logger->records[1]['context']['reason']));
        $this->events->record(WikiSpaceAccessChange::OwnerRecovered, WikiSnapshots::space($this->space), null, [], []);
        self::assertNull($this->logger->records[2]['context']['reason']);
    }

    public function testInsideAWikiScopeTheEventWaitsForTheEnd(): void
    {
        $deferral   = new WikiEventDeferral();
        $repository = $this->createStub(WikiSpaceRepositoryInterface::class);
        $events     = new WikiSpaceAccessEvents($repository, $this->dispatcher, $deferral);
        $deferral->run(function () use ($events): void {
            $events->record(WikiSpaceAccessChange::Archived, WikiSnapshots::space($this->space), null, ['archived' => false], ['archived' => true]);
            self::assertSame([], $this->heard);
        });
        self::assertCount(1, $this->heard);

        // Without a deferral it is dispatched at once.
        (new WikiSpaceAccessEvents($repository, $this->dispatcher))->record(WikiSpaceAccessChange::Unarchived, WikiSnapshots::space($this->space), null, [], []);
        self::assertCount(2, $this->heard);
    }

    public function testTheSpaceEventsAreTranslated(): void
    {
        $before = WikiSnapshots::space($this->space);
        $this->space->setName('Operations');
        $this->space->changeSlug('operations');
        $after = WikiSnapshots::space($this->space);
        $actor = WikiUserRef::ofId(TestUser::class, 'u-1');
        $at    = new DateTimeImmutable();

        $this->dispatcher->dispatch(new WikiSpaceLifecycleEvent(WikiSpaceLifecycleAction::Rename, $after, $before, $actor, $at), WikiEvents::SPACE_RENAMED);
        $this->dispatcher->dispatch(new WikiSpaceLifecycleEvent(WikiSpaceLifecycleAction::Archive, $after, $before, $actor, $at), WikiEvents::SPACE_ARCHIVED);
        $this->dispatcher->dispatch(new WikiSpaceLifecycleEvent(WikiSpaceLifecycleAction::Unarchive, $after, $before, $actor, $at), WikiEvents::SPACE_UNARCHIVED);
        $this->dispatcher->dispatch(new WikiSpaceLifecycleEvent(WikiSpaceLifecycleAction::Publish, $after, $before, $actor, $at), WikiEvents::SPACE_PUBLISHED);
        $this->dispatcher->dispatch(new WikiSpaceLifecycleEvent(WikiSpaceLifecycleAction::Unpublish, $after, $before, $actor, $at), WikiEvents::SPACE_UNPUBLISHED);
        // Not access changes: an icon (dispatched under a lifecycle name here on purpose) and a page batch of the trash.
        $this->dispatcher->dispatch(new WikiSpaceLifecycleEvent(WikiSpaceLifecycleAction::Icon, $after, $before, $actor, $at), WikiEvents::SPACE_RENAMED);
        $this->dispatcher->dispatch(new WikiTrashEvent($this->space, 'b-1', 'Page', ['p-1'], new TestUser('u-1', 'one')), WikiEvents::PAGE_TRASHED);
        $this->dispatcher->dispatch(new WikiTrashEvent($this->space, 'b-1', 'Page', ['p-1']), WikiEvents::TRASH_RESTORED);
        $this->dispatcher->dispatch(new WikiTrashEvent($this->space, 'b-2', 'Ops', ['p-1', 'p-2'], new TestUser('u-1', 'one'), WikiTrashKind::Space), WikiEvents::PAGE_TRASHED);
        $this->dispatcher->dispatch(new WikiTrashEvent($this->space, 'b-2', 'Ops', ['p-1', 'p-2'], null, WikiTrashKind::Space), WikiEvents::TRASH_RESTORED);
        $this->dispatcher->dispatch(new WikiSpacePurgedEvent($after, 5, $actor, $at), WikiEvents::SPACE_PURGED);

        self::assertSame(['renamed', 'archived', 'unarchived', 'published', 'unpublished', 'trashed', 'restored', 'deleted'], array_map(static fn (WikiSpaceAccessChangedEvent $e): string => $e->change->value, $this->heard));
        self::assertSame(['name' => 'Ops', 'slug' => 'ops'], $this->heard[0]->before);
        self::assertSame(['name' => 'Operations', 'slug' => 'operations'], $this->heard[0]->after);
        self::assertSame(['archived' => true], $this->heard[1]->after);
        self::assertSame(['archived' => false], $this->heard[2]->after);
        self::assertSame(['published' => true], $this->heard[3]->after);
        self::assertSame(['published' => false], $this->heard[4]->after);
        self::assertSame(['trashed' => true, 'trash_batch_id' => 'b-2', 'pages' => 2], $this->heard[5]->after);
        self::assertSame('u-1', $this->heard[5]->actorId());
        self::assertSame(['trashed' => false], $this->heard[6]->after);
        self::assertNull($this->heard[6]->actor);
        self::assertSame(['exists' => true, 'name' => 'Operations', 'slug' => 'operations'], $this->heard[7]->before);
        self::assertSame(['exists' => false, 'pages' => 5], $this->heard[7]->after);
        foreach ($this->heard as $event) {
            self::assertSame($this->space->getId(), $event->spaceId);
        }
    }
}
