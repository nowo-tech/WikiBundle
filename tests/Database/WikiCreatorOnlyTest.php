<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Closure;
use Doctrine\ORM\EntityManager;
use InvalidArgumentException;
use LogicException;
use Nowo\WikiBundle\Command\WikiSpaceRecoverOwnerCommand;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessChangedEvent;
use Nowo\WikiBundle\Event\WikiSpaceAccessCheckEvent;
use Nowo\WikiBundle\Event\WikiSpaceLifecycleEvent;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Published\WikiPagePublication;
use Nowo\WikiBundle\Published\WikiPublicationOperations;
use Nowo\WikiBundle\Query\WikiSpaceCriteria;
use Nowo\WikiBundle\Query\WikiSpaceQuery;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiSpaceRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiTrashRepository;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Security\WikiArchivedSpaceAccessChecker;
use Nowo\WikiBundle\Security\WikiCreatorOnlySpaceAccessChecker;
use Nowo\WikiBundle\Security\WikiCreatorOnlyViewer;
use Nowo\WikiBundle\Service\WikiSpaceOperations;
use Nowo\WikiBundle\Service\WikiSpaceService;
use Nowo\WikiBundle\Space\WikiSpaceAccessChangeSubscriber;
use Nowo\WikiBundle\Space\WikiSpaceAccessDeniedException;
use Nowo\WikiBundle\Space\WikiSpaceAccessEvents;
use Nowo\WikiBundle\Space\WikiSpaceAccessMode;
use Nowo\WikiBundle\Space\WikiSpaceLifecycle;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleAction;
use Nowo\WikiBundle\Space\WikiSpaceNotFoundException;
use Nowo\WikiBundle\Space\WikiSpacePurger;
use Nowo\WikiBundle\Space\WikiSpacePurgeResult;
use Nowo\WikiBundle\Space\WikiSpaceStateException;
use Nowo\WikiBundle\Space\WikiSpaceVersionConflictException;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Trash\WikiTrashBatch;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Nowo\WikiBundle\User\WikiUserClassPolicy;
use Nowo\WikiBundle\Util\WikiSlugger;
use Nowo\WikiBundle\ValueObject\WikiNewSpace;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function array_map;
use function in_array;
use function sort;
use function str_repeat;

/**
 * 2.7 (WK-CREATOR-ONLY) on SQLite and — through WIKI_TEST_DATABASE_URL — MySQL, MariaDB and PostgreSQL: the creator
 * recorded at creation, the mode (its creator only, under the space lock), the lifecycle of a creator-only space (its
 * creator only; a trusted call may only delete it), the publication refused, the host-facing lists (space query, trash
 * entries) and the operator's audited recovery command.
 */
final class WikiCreatorOnlyTest extends TestCase
{
    private EntityManager $em;

    private WikiTransactionRunner $runner;

    private EventDispatcher $dispatcher;

    private RecordingLogger $logger;

    /** @var list<WikiSpaceAccessChangedEvent> */
    private array $changes = [];

    private WikiSpace $vault;

    private WikiSpace $open;

    private TestUserEntity $author;

    private WikiUserRef $ana;

    private WikiUserRef $admin;

    /** @var list<WikiAction> what the host grants everyone (a space manager, an administrator) */
    private array $hostGrants;

    protected function setUp(): void
    {
        $this->em         = WikiTestDatabase::create(publishedSpaces: true, creatorOnly: true);
        $this->runner     = new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0);
        $this->dispatcher = new EventDispatcher();
        $this->logger     = new RecordingLogger();
        $this->dispatcher->addListener(WikiEvents::SPACE_ACCESS_CHANGED, function (WikiSpaceAccessChangedEvent $event): void {
            $this->changes[] = $event;
        });
        $this->hostGrants = WikiAction::cases();

        $this->author = new TestUserEntity('u-author');
        $this->vault  = new WikiSpace('vault', 'Vault', WikiSpaceOwnerScope::Team, 'org-1');
        $this->vault->recordCreator('u-ana');
        $this->vault->changeCreatorOnly(true);
        $this->open = new WikiSpace('open', 'Open', WikiSpaceOwnerScope::Team, 'org-1');
        $this->open->recordCreator('u-ana');
        foreach ([$this->author, $this->vault, $this->open] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->ana   = WikiUserRefs::fromUser(new TestUser('u-ana', 'ana'));
        $this->admin = WikiUserRefs::fromUser(new TestUser('u-admin', 'admin', ['ROLE_SUPER_ADMIN']));
    }

    public function testTheCreatorIsRecordedAndASpaceMayBeCreatedCreatorOnly(): void
    {
        $operations = $this->operations(true);
        $id         = $operations->createSpaceFrom(new WikiNewSpace('secret', 'Secret', 'org-1', creatorId: 'u-ana', creatorOnly: true));
        $plain      = $operations->createSpaceFrom(new WikiNewSpace('plain', 'Plain', 'org-1', creatorId: 'u-bob'));
        $nobody     = $operations->createSpaceFrom(new WikiNewSpace('nobody', 'Nobody', 'org-1'));
        $this->em->clear();

        $secret = $operations->findSpace($id);
        self::assertSame('u-ana', $secret?->creatorId);
        self::assertTrue($secret->creatorOnly);
        self::assertSame('u-bob', $operations->findSpace($plain)?->creatorId);
        self::assertFalse($operations->findSpace($plain)->creatorOnly);
        self::assertNull($operations->findSpace($nobody)?->creatorId);

        // Without the option the creator is not recorded (no column) and a creator-only space is refused.
        $off = $this->operations(false);
        self::assertNull($off->findSpace($off->createSpaceFrom(new WikiNewSpace('later', 'Later', 'org-1', creatorId: 'u-ana')))?->creatorId);
        foreach ([
            [$off, new WikiNewSpace('x1', 'X', 'org-1', creatorId: 'u-ana', creatorOnly: true), LogicException::class],
            [$operations, new WikiNewSpace('x2', 'X', 'org-1', creatorOnly: true), InvalidArgumentException::class],
            [$operations, new WikiNewSpace('x3', 'X', 'org-1', creatorId: ' u-ana'), InvalidArgumentException::class],
        ] as [$ops, $new, $expected]) {
            try {
                $ops->createSpaceFrom($new);
                self::fail('Expected ' . $expected);
            } catch (InvalidArgumentException|LogicException $exception) {
                self::assertInstanceOf($expected, $exception);
            }
        }
        self::assertNull($operations->findSpaceBySlug(WikiSpaceOwnerScope::Team, 'org-1', 'x2'));
    }

    public function testOnlyTheCreatorTurnsTheModeOnAndOff(): void
    {
        $mode = $this->mode();
        self::assertTrue($mode->isEnabled());
        self::assertTrue($mode->canChange($this->open->getId(), $this->ana));
        self::assertFalse($mode->canChange($this->open->getId(), $this->admin));
        self::assertFalse($mode->canChange('missing', $this->ana));
        // Audit ZJO-1: another user class with Ana's id is not Ana.
        self::assertFalse($mode->canChange($this->open->getId(), $this->otherClassAna()));
        try {
            $mode->enableCreatorOnly($this->open->getId(), $this->otherClassAna());
            self::fail('Another class with the creator id turned the mode on.');
        } catch (WikiSpaceAccessDeniedException) {
        }
        try {
            $mode->disableCreatorOnly($this->vault->getId(), $this->otherClassAna());
            self::fail('Another class with the creator id saw the space.');
        } catch (WikiSpaceNotFoundException) {
        }

        // Someone else (a manager, an administrator the host grants everything): refused, nothing written.
        try {
            $mode->enableCreatorOnly($this->open->getId(), $this->admin);
            self::fail('An administrator turned the mode on.');
        } catch (WikiSpaceAccessDeniedException $denied) {
            self::assertSame(WikiSpaceLifecycleAction::CreatorOnlyOn, $denied->action);
        }
        // ... and the creator-only space is not even there for them.
        foreach ([fn (): WikiSpaceSnapshot => $mode->disableCreatorOnly($this->vault->getId(), $this->admin), fn (): WikiSpaceSnapshot => $mode->disableCreatorOnly('missing', $this->ana)] as $call) {
            try {
                $call();
                self::fail('Expected a missing space.');
            } catch (WikiSpaceNotFoundException) {
            }
        }

        $on = $mode->enableCreatorOnly($this->open->getId(), $this->ana, 1);
        self::assertTrue($on->creatorOnly);
        self::assertSame(2, $on->version);
        self::assertSame(2, $mode->enableCreatorOnly($this->open->getId(), $this->ana)->version, 'a repeated call writes nothing');
        $off = $mode->disableCreatorOnly($this->open->getId(), $this->ana);
        self::assertFalse($off->creatorOnly);

        self::assertSame(['creator_only_enabled', 'creator_only_disabled'], array_map(static fn (WikiSpaceAccessChangedEvent $e): string => $e->change->value, $this->changes));
        self::assertSame(['creator_only' => false, 'creator_id' => 'u-ana'], $this->changes[0]->before);
        self::assertSame(['creator_only' => true, 'creator_id' => 'u-ana'], $this->changes[0]->after);
        self::assertSame('u-ana', $this->changes[0]->actorId());

        try {
            $mode->enableCreatorOnly($this->open->getId(), $this->ana, 1);
            self::fail('A stale version was accepted.');
        } catch (WikiSpaceVersionConflictException) {
        }
    }

    public function testTheHostsRulesAndListenersCanOnlyNarrowTheMode(): void
    {
        // The creator without Manage from the host: refused.
        $this->hostGrants = [WikiAction::View];
        try {
            $this->mode()->enableCreatorOnly($this->open->getId(), $this->ana);
            self::fail('The creator without Manage turned the mode on.');
        } catch (WikiSpaceAccessDeniedException) {
        }
        self::assertFalse($this->mode()->canChange($this->open->getId(), $this->ana));
        // Not even View: the space is missing for them.
        $this->hostGrants = [];
        try {
            $this->mode()->enableCreatorOnly($this->open->getId(), $this->ana);
            self::fail('The creator without View turned the mode on.');
        } catch (WikiSpaceNotFoundException) {
        }

        $this->hostGrants = WikiAction::cases();
        $this->dispatcher->addListener(WikiEvents::SPACE_ACCESS_CHECK, static function (WikiSpaceAccessCheckEvent $event): void {
            $event->deny();
        });
        try {
            $this->mode()->enableCreatorOnly($this->open->getId(), $this->ana);
            self::fail('A denying listener was ignored.');
        } catch (WikiSpaceAccessDeniedException) {
        }
        self::assertSame([], $this->changes);
    }

    public function testTheModeIsRefusedInTheTrashWhilePurgingAndWithoutTheOption(): void
    {
        // Trashed between the check and the lock: refused under the lock.
        $mode = $this->mode();
        $this->armAfterAuthorize($mode, function (): void {
            $this->em->getConnection()->executeStatement('UPDATE wiki_spaces SET trashed_at = CURRENT_TIMESTAMP, trash_batch_id = ? WHERE id = ?', ['b-1', $this->open->getId()]);
        });
        try {
            $mode->enableCreatorOnly($this->open->getId(), $this->ana);
            self::fail('A trashed space changed mode.');
        } catch (WikiSpaceStateException $state) {
            self::assertSame(WikiSpaceStateException::TRASHED, $state->reason);
        }
        // In the trash it is absent (the archived rule refuses a trashed space to everyone).
        $this->em->clear();
        self::assertFalse($this->mode()->canChange($this->open->getId(), $this->ana));
        try {
            $this->mode()->enableCreatorOnly($this->open->getId(), $this->ana);
            self::fail('A trashed space changed mode.');
        } catch (WikiSpaceNotFoundException) {
        }
        $this->em->getConnection()->executeStatement('UPDATE wiki_spaces SET trashed_at = NULL, trash_batch_id = NULL, archived_at = CURRENT_TIMESTAMP, purge_started_at = CURRENT_TIMESTAMP WHERE id = ?', [$this->open->getId()]);
        $this->em->clear();
        try {
            $this->mode()->enableCreatorOnly($this->open->getId(), $this->ana);
            self::fail('A space being purged changed mode.');
        } catch (WikiSpaceStateException $state) {
            self::assertSame(WikiSpaceStateException::PURGING, $state->reason);
        }

        $disabled = $this->mode(false);
        self::assertFalse($disabled->isEnabled());
        self::assertFalse($disabled->canChange($this->open->getId(), $this->ana));
        foreach ([fn (): WikiSpaceSnapshot => $disabled->enableCreatorOnly($this->open->getId(), $this->ana), fn (): WikiSpaceSnapshot => $disabled->recoverOwner($this->vault->getId(), 'u-x', 'r')] as $call) {
            try {
                $call();
                self::fail('The mode was used without the option.');
            } catch (LogicException) {
            }
        }
    }

    public function testTheCreatorIsReadAgainUnderTheLock(): void
    {
        // The operator names another creator between the check and the lock: the change is refused, nothing written.
        $mode = $this->mode();
        $this->armAfterAuthorize($mode, function (): void {
            $this->em->getConnection()->executeStatement('UPDATE wiki_spaces SET creator_id = ? WHERE id = ?', ['u-carol', $this->open->getId()]);
        });
        try {
            $mode->enableCreatorOnly($this->open->getId(), $this->ana);
            self::fail('A creator replaced meanwhile still changed the mode.');
        } catch (WikiSpaceAccessDeniedException) {
        }

        // And on a creator-only space whose creator changed meanwhile, the space is gone for the old creator.
        $this->em->clear();
        $this->armAfterAuthorize($mode, function (): void {
            $this->em->getConnection()->executeStatement('UPDATE wiki_spaces SET creator_id = ? WHERE id = ?', ['u-carol', $this->vault->getId()]);
        });
        try {
            $mode->disableCreatorOnly($this->vault->getId(), $this->ana);
            self::fail('The old creator still changed the mode.');
        } catch (WikiSpaceNotFoundException) {
        }
        self::assertSame([], $this->changes);
    }

    public function testTheOperatorRecoversTheOwnerThroughTheAuditedCommand(): void
    {
        $tester = new CommandTester(new WikiSpaceRecoverOwnerCommand($this->mode(), new DoctrineOrmWikiSpaceRepository($this->em)));
        $id     = $this->vault->getId();

        self::assertSame(Command::INVALID, $tester->execute(['space' => $id, 'user' => 'u-bob'], ['interactive' => false]));
        self::assertStringContainsString('--reason', $tester->getDisplay());
        self::assertSame(Command::FAILURE, $tester->execute(['space' => 'missing', 'user' => 'u-bob', '--reason' => 'left'], ['interactive' => false]));
        self::assertStringContainsString('not found', $tester->getDisplay());
        self::assertSame(Command::FAILURE, $tester->execute(['space' => $id, 'user' => 'u-bob', '--reason' => 'left'], ['interactive' => false]));
        self::assertStringContainsString('Not confirmed', $tester->getDisplay());
        self::assertSame(Command::FAILURE, $tester->execute(['space' => $id, 'user' => 'u-bob', '--reason' => 'left', '--confirm' => 'something else'], ['interactive' => false]));
        $tester->setInputs(['nope']);
        self::assertSame(Command::FAILURE, $tester->execute(['space' => $id, 'user' => 'u-bob', '--reason' => 'left'], ['interactive' => true]));
        self::assertSame(Command::FAILURE, $tester->execute(['space' => $id, 'user' => ' u-bob', '--reason' => 'left', '--confirm' => $id], ['interactive' => false]));
        self::assertStringContainsString('Invalid user id', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['space' => $id, 'user' => 'u-bob', '--reason' => '   ', '--confirm' => $id], ['interactive' => false]));
        // Audit ZJO-4: the reason is bounded.
        self::assertSame(Command::INVALID, $tester->execute(['space' => $id, 'user' => 'u-bob', '--reason' => str_repeat('é', 501), '--confirm' => $id], ['interactive' => false]));
        self::assertStringContainsString('at most 500 characters', $tester->getDisplay());
        self::assertSame([], $this->changes, 'nothing was changed so far');

        $tester->setInputs([$id]);
        self::assertSame(Command::SUCCESS, $tester->execute(['space' => $id, 'user' => 'u-bob', '--reason' => 'Ana left the company'], ['interactive' => true]));
        self::assertStringContainsString('creator u-ana, creator-only on', $tester->getDisplay());
        self::assertStringContainsString('now has creator u-bob', $tester->getDisplay());
        $this->em->clear();
        $space = $this->em->find(WikiSpace::class, $id);
        self::assertSame('u-bob', $space?->getCreatorId());
        self::assertTrue($space->isCreatorOnly());
        self::assertTrue($space->isHiddenFrom('u-ana'));

        self::assertCount(1, $this->changes);
        self::assertSame('owner_recovered', $this->changes[0]->change->value);
        self::assertNull($this->changes[0]->actor);
        self::assertSame(['creator_id' => 'u-ana', 'creator_only' => true], $this->changes[0]->before);
        self::assertSame(['creator_id' => 'u-bob', 'creator_only' => true, 'reason' => 'Ana left the company'], $this->changes[0]->after);
        self::assertSame(['warning: Wiki space owner recovered by the operator.'], $this->logger->lines());
        // Audit ZJO-4: the log alone tells who was replaced by whom, and why.
        $context = $this->logger->records[0]['context'];
        self::assertSame(['u-ana', 'u-bob', 'Ana left the company'], [$context['creator_id_before'], $context['creator_id_after'], $context['reason']]);

        // A space without a known creator gets one the same way (then its creator may make it creator-only).
        self::assertSame(Command::SUCCESS, (new CommandTester(new WikiSpaceRecoverOwnerCommand($this->mode(), new DoctrineOrmWikiSpaceRepository($this->em))))->execute(['space' => $this->spaceWithoutCreator(), 'user' => 'u-ana', '--reason' => 'pre-2.7 space', '--confirm' => $this->spaceWithoutCreator()], ['interactive' => false]));

        // The service refuses what the command could not send.
        try {
            $this->mode()->recoverOwner($id, 'u-bob', str_repeat('x', 501));
            self::fail('An oversized reason was accepted.');
        } catch (InvalidArgumentException) {
        }
        try {
            $this->mode()->recoverOwner($id, ' u-bob', 'x');
            self::fail('An invalid user id was accepted.');
        } catch (InvalidArgumentException) {
        }
        // The space goes between the command's read and the recovery: refused, exit 1.
        $gone       = $this->em->find(WikiSpace::class, $id);
        $repository = $this->createStub(WikiSpaceRepositoryInterface::class);
        $repository->method('findById')->willReturn($gone);
        $this->em->getConnection()->executeStatement('DELETE FROM wiki_spaces WHERE id = ?', [$id]);
        $this->em->clear();
        $racing = new CommandTester(new WikiSpaceRecoverOwnerCommand($this->mode(), $repository));
        self::assertSame(Command::FAILURE, $racing->execute(['space' => $id, 'user' => 'u-carol', '--reason' => 'r', '--confirm' => $id], ['interactive' => false]));
        self::assertStringContainsString('Space not found', $racing->getDisplay());
        try {
            $this->mode()->recoverOwner('NOT-A-UUID', 'u-bob', 'x');
            self::fail('An invalid space id was accepted.');
        } catch (InvalidArgumentException) {
        }
        try {
            $this->mode()->recoverOwner('00000000-0000-4000-8000-000000000000', 'u-bob', 'x');
            self::fail('An unknown space was recovered.');
        } catch (WikiSpaceNotFoundException) {
        }
    }

    public function testALifecycleChangeOfACreatorOnlySpaceIsItsCreatorsAlone(): void
    {
        $lifecycle = $this->lifecycle();
        $id        = $this->vault->getId();
        foreach ([
            'rename'    => static fn (?WikiUserRef $actor): WikiSpaceSnapshot => $lifecycle->renameSpace($id, 'Mine now', null, $actor),
            'icon'      => static fn (?WikiUserRef $actor): WikiSpaceSnapshot => $lifecycle->setSpaceIcon($id, 'tabler:lock', $actor),
            'archive'   => static fn (?WikiUserRef $actor): WikiSpaceSnapshot => $lifecycle->archiveSpace($id, $actor),
            'unarchive' => static fn (?WikiUserRef $actor): WikiSpaceSnapshot => $lifecycle->unarchiveSpace($id, $actor),
            'trash'     => static fn (?WikiUserRef $actor): WikiTrashBatch => $lifecycle->trashSpace($id, $actor),
            'purge'     => static fn (?WikiUserRef $actor): WikiSpacePurgeResult => $lifecycle->purgeSpace($id, $actor, true),
        ] as $what => $call) {
            foreach ([$this->admin, WikiUserRefs::fromUser(new TestUser('U-Ana', 'look-alike')), new WikiUserRef(TestUser::class, null, 'ana'), $this->otherClassAna()] as $actor) {
                try {
                    $call($actor);
                    self::fail($what . ' by someone else.');
                } catch (WikiSpaceNotFoundException) {
                }
            }
            if ($what !== 'purge') {
                try {
                    $call(null);
                    self::fail($what . ' by a trusted call.');
                } catch (WikiSpaceNotFoundException) {
                }
            }
        }
        $this->em->clear();
        self::assertSame('Vault', $this->em->find(WikiSpace::class, $id)?->getName());

        // The creator renames, trashes and restores it (the trash asks the archived rule directly).
        self::assertSame('Ana\'s vault', $lifecycle->renameSpace($id, 'Ana\'s vault', null, $this->ana)->name);
        $batch = $lifecycle->trashSpace($id, $this->ana);
        try {
            $lifecycle->restoreSpace($batch->batchId, $this->admin);
            self::fail('Someone else restored it.');
        } catch (WikiSpaceNotFoundException) {
        }
        try {
            $lifecycle->restoreSpace($batch->batchId);
            self::fail('A trusted call restored it.');
        } catch (WikiSpaceNotFoundException) {
        }
        self::assertFalse($lifecycle->restoreSpace($batch->batchId, $this->ana)->isTrashed());
        self::assertSame(['renamed', 'trashed', 'restored'], array_map(static fn (WikiSpaceAccessChangedEvent $e): string => $e->change->value, $this->changes));

        // A trusted call may still delete it (the host's erasure, the trash retention).
        self::assertTrue($lifecycle->purgeSpace($id, null, true)->finished);
        self::assertSame('deleted', $this->changes[3]->change->value);
    }

    public function testACreatorOnlySpaceIsNeverPublished(): void
    {
        $publication = new WikiPublicationOperations($this->runner, new DoctrineOrmWikiSpaceRepository($this->em), new DoctrineOrmWikiPageRepository($this->em), $this->checker(), $this->dispatcher);
        $page        = $this->page($this->vault, 'runbook');
        foreach ([fn (): WikiSpaceSnapshot => $publication->publishSpace($this->vault->getId(), $this->ana), fn (): WikiSpaceSnapshot => $publication->publishSpace($this->vault->getId()), fn (): WikiPagePublication => $publication->publishPage($page->getId(), $this->ana)] as $call) {
            try {
                $call();
                self::fail('A creator-only space was published.');
            } catch (WikiSpaceStateException $state) {
                self::assertSame(WikiSpaceStateException::CREATOR_ONLY, $state->reason);
            }
        }
        // Someone else meets a missing space.
        try {
            $publication->publishSpace($this->vault->getId(), $this->admin);
            self::fail('Someone else saw the space.');
        } catch (WikiSpaceNotFoundException) {
        }
        // Turning the mode on takes a publication back.
        self::assertTrue($publication->publishSpace($this->open->getId(), $this->ana)->isPublished());
        $unpublished = [];
        $this->dispatcher->addListener(WikiEvents::SPACE_UNPUBLISHED, static function (WikiSpaceLifecycleEvent $event) use (&$unpublished): void {
            $unpublished[] = $event;
        });
        $this->dispatcher->addSubscriber(new WikiSpaceAccessChangeSubscriber($this->events()));
        $this->changes = [];
        self::assertNull($this->mode()->enableCreatorOnly($this->open->getId(), $this->ana)->publishedAt);
        // Audit ZJO-2: said as an unpublish (event and access change), not silently.
        self::assertCount(1, $unpublished);
        self::assertSame(WikiSpaceLifecycleAction::Unpublish, $unpublished[0]->action);
        self::assertTrue($unpublished[0]->before->isPublished());
        self::assertFalse($unpublished[0]->space->isPublished());
        self::assertSame('u-ana', $unpublished[0]->actor?->id);
        self::assertSame(['creator_only_enabled', 'unpublished'], array_map(static fn (WikiSpaceAccessChangedEvent $e): string => $e->change->value, $this->changes));
        // Turning it off again publishes nothing back, and an unpublished space says nothing more.
        $this->mode()->disableCreatorOnly($this->open->getId(), $this->ana);
        $this->mode()->enableCreatorOnly($this->open->getId(), $this->ana);
        self::assertCount(1, $unpublished);
    }

    public function testTheHostsListsLeaveTheSpaceOutForEveryoneButItsCreator(): void
    {
        $query = new WikiSpaceQuery($this->runner, true, true, $this->viewer());
        $all   = WikiSpaceCriteria::forOwners(WikiSpaceOwnerScope::Team, ['org-1']);
        self::assertSame(['open', 'vault'], array_map(static fn (WikiSpaceSnapshot $s): string => $s->slug, $query->findSpaces($all)), 'without a viewer: the stored truth');
        self::assertSame(2, $query->countSpaces($all));
        $vault = $query->findSpacesByIds([$this->vault->getId()])[$this->vault->getId()];
        self::assertTrue($vault->creatorOnly);
        self::assertSame('u-ana', $vault->creatorId);

        foreach ([$this->admin, WikiUserRefs::fromUser(new TestUser('U-ANA', 'look-alike')), new WikiUserRef(TestUser::class, null, 'nobody'), $this->otherClassAna()] as $viewer) {
            $criteria = WikiSpaceCriteria::forOwners(WikiSpaceOwnerScope::Team, ['org-1'], visibleTo: $viewer);
            self::assertSame(['open'], array_map(static fn (WikiSpaceSnapshot $s): string => $s->slug, $query->findSpaces($criteria)));
            self::assertSame(1, $query->countSpaces($criteria));
        }
        $mine = WikiSpaceCriteria::forOwners(WikiSpaceOwnerScope::Team, ['org-1'], visibleTo: $this->ana);
        self::assertSame(['open', 'vault'], array_map(static fn (WikiSpaceSnapshot $s): string => $s->slug, $query->findSpaces($mine)));
        self::assertSame(2, $query->countSpaces($mine));

        // Without the option the filter and the columns are not used.
        $plain = new WikiSpaceQuery($this->runner, true);
        self::assertFalse($plain->findSpacesByIds([$this->vault->getId()])[$this->vault->getId()]->creatorOnly);
        self::assertSame(2, $plain->countSpaces(WikiSpaceCriteria::forOwners(WikiSpaceOwnerScope::Team, ['org-1'], visibleTo: $this->admin)));

        // The common trash page of a host: the batches of a creator-only space are its creator's only.
        $pages = new DoctrineOrmWikiPageRepository($this->em);
        $trash = new WikiTrashService($pages, new DoctrineOrmWikiTrashRepository($this->em), $pages, $this->dispatcher, runner: $this->runner, creatorOnlyViewer: $this->viewer());
        $trash->delete($this->page($this->vault, 'old'), new TestUser('u-ana', 'ana'));
        $trash->delete($this->page($this->open, 'older'), new TestUser('u-ana', 'ana'));
        $ids    = [$this->vault->getId(), $this->open->getId()];
        $titles = static function (array $batches): array {
            $titles = array_map(static fn ($b): string => $b->title, $batches);
            sort($titles);

            return $titles;
        };
        self::assertSame(['old', 'older'], $titles($trash->entriesOf($ids, viewer: $this->ana)));
        self::assertSame(['older'], $titles($trash->entriesOf($ids, viewer: $this->admin)));
        self::assertSame(['older'], $titles($trash->entriesOf($ids, viewer: $this->otherClassAna())));
        self::assertSame(['older'], $titles($trash->entriesOf($ids)));
        // The space itself in the trash.
        $this->lifecycle()->trashSpace($this->vault->getId(), $this->ana);
        self::assertSame(['Vault', 'older'], $titles($trash->entriesOf($ids, viewer: $this->ana)));
        self::assertSame(['older'], $titles($trash->entriesOf($ids, viewer: $this->admin)));
    }

    /** Audit ZJO-1: an administrator class that happens to have Ana's id. */
    private function otherClassAna(): WikiUserRef
    {
        return WikiUserRef::ofId('App\\Entity\\Admin', 'u-ana', 'ana-admin', ['ROLE_SUPER_ADMIN']);
    }

    private function spaceWithoutCreator(): string
    {
        $space = $this->em->getRepository(WikiSpace::class)->findOneBy(['slug' => 'legacy']);
        if (!$space instanceof WikiSpace) {
            $space = new WikiSpace('legacy', 'Legacy', WikiSpaceOwnerScope::Team, 'org-1');
            $this->em->persist($space);
            $this->em->flush();
        }

        return $space->getId();
    }

    /** Runs `$race` once, right after the mode's authorization and before its unit takes the lock. */
    private function armAfterAuthorize(WikiSpaceAccessMode $mode, Closure $race): void
    {
        unset($mode);
        $this->dispatcher->addListener(WikiEvents::SPACE_ACCESS_CHECK, $listener = function () use ($race, &$listener): void {
            $this->dispatcher->removeListener(WikiEvents::SPACE_ACCESS_CHECK, $listener);
            $race();
        });
    }

    private function page(WikiSpace $space, string $slug): WikiPage
    {
        $page     = new WikiPage($this->em->find(WikiSpace::class, $space->getId()) ?? $space, $slug, $slug);
        $revision = new WikiPageRevision($page, 1, '<p>' . $slug . '</p>', $this->author, $slug);
        $page->setCurrentRevision($revision);
        $this->em->persist($page);
        $this->em->persist($revision);
        $this->em->flush();

        return $page;
    }

    private function checker(): WikiCreatorOnlySpaceAccessChecker
    {
        return new WikiCreatorOnlySpaceAccessChecker(new WikiArchivedSpaceAccessChecker(new CallbackSpaceAccessChecker(fn (WikiAction $action): bool => in_array($action, $this->hostGrants, true))), $this->viewer());
    }

    /** The viewer ids of `user_class` TestUser (audit ZJO-1). */
    private function viewer(): WikiCreatorOnlyViewer
    {
        return new WikiCreatorOnlyViewer(new WikiUserClassPolicy(TestUser::class));
    }

    private function events(): WikiSpaceAccessEvents
    {
        return new WikiSpaceAccessEvents(new DoctrineOrmWikiSpaceRepository($this->em), $this->dispatcher, null, $this->logger);
    }

    private function mode(bool $enabled = true): WikiSpaceAccessMode
    {
        return new WikiSpaceAccessMode($this->runner, new DoctrineOrmWikiSpaceRepository($this->em), $this->checker(), $this->dispatcher, $this->events(), $enabled, $this->viewer());
    }

    private function operations(bool $creatorOnly): WikiSpaceOperations
    {
        $spaces = new DoctrineOrmWikiSpaceRepository($this->em);

        return new WikiSpaceOperations(new WikiSpaceService($spaces, new WikiSlugger()), $spaces, $this->runner, creatorOnlyEnabled: $creatorOnly);
    }

    private function lifecycle(): WikiSpaceLifecycle
    {
        $archived = new WikiArchivedSpaceAccessChecker(new CallbackSpaceAccessChecker(fn (WikiAction $action): bool => in_array($action, $this->hostGrants, true)));
        $this->dispatcher->addSubscriber(new WikiSpaceAccessChangeSubscriber($this->events()));

        return new WikiSpaceLifecycle(
            $this->runner,
            new DoctrineOrmWikiSpaceRepository($this->em),
            new WikiSpacePurger($this->runner, ['trash' => true, 'comments' => true, 'history_timeline' => true, 'collaboration' => true]),
            new WikiSlugger(),
            new WikiCreatorOnlySpaceAccessChecker($archived, $this->viewer()),
            $this->dispatcher,
            trashEnabled: true,
            archivedRule: $archived,
            creatorOnlyViewer: $this->viewer(),
        );
    }
}
