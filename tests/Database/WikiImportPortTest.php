<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Exception;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Attachment\LocalWikiAttachmentStorage;
use Nowo\WikiBundle\Attachment\WikiAttachmentLimits;
use Nowo\WikiBundle\Attachment\WikiAttachmentScannerInterface;
use Nowo\WikiBundle\Attachment\WikiAttachmentService;
use Nowo\WikiBundle\Backlink\WikiPageReferenceIndex;
use Nowo\WikiBundle\Entity\WikiAttachment;
use Nowo\WikiBundle\Entity\WikiImportRef;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageReference;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiImportFinishedEvent;
use Nowo\WikiBundle\Import\DenyingWikiImportPolicy;
use Nowo\WikiBundle\Import\Model\WikiImportAuthor;
use Nowo\WikiBundle\Import\Model\WikiImportFile;
use Nowo\WikiBundle\Import\Model\WikiImportFileResult;
use Nowo\WikiBundle\Import\Model\WikiImportIssue;
use Nowo\WikiBundle\Import\Model\WikiImportPage;
use Nowo\WikiBundle\Import\Model\WikiImportPageResult;
use Nowo\WikiBundle\Import\Model\WikiImportReport;
use Nowo\WikiBundle\Import\Model\WikiImportSession;
use Nowo\WikiBundle\Import\Model\WikiImportStart;
use Nowo\WikiBundle\Import\WikiImporter;
use Nowo\WikiBundle\Import\WikiImportException;
use Nowo\WikiBundle\Import\WikiImportPolicyInterface;
use Nowo\WikiBundle\Interchange\Json\WikiImportUrls;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Markdown\WikiMarkdownReferenceExtractor;
use Nowo\WikiBundle\Port\Internal\WikiAttachmentLimitsProviderInterface;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiAttachmentRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiSpaceRepository;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Security\WikiCreatorOnlyViewer;
use Nowo\WikiBundle\Security\WikiSpaceCreatorOnlyPolicy;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Space\WikiSpacePurger;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\LoadReadinessFactory;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\User\WikiUserClassPolicy;
use Nowo\WikiBundle\Util\WikiSlugger;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

use function array_map;
use function count;
use function file_put_contents;
use function glob;
use function hash;
use function is_dir;
use function mkdir;
use function rmdir;
use function sort;
use function str_repeat;
use function strlen;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * 2.15 (Beacon spec 325, D-20261225-11): the import port on SQLite and — through WIKI_TEST_DATABASE_URL — MySQL,
 * MariaDB and PostgreSQL. Idempotent upserts by external id, parents after children, files through the attachment
 * rules, no page events, the policy port (deny by default), the creator-only rule, read-only spaces, the sanitiser of
 * every save, the source's times kept, the report and the conflict answer.
 */
final class WikiImportPortTest extends TestCase
{
    private EntityManager $em;

    private WikiTransactionRunner $runner;

    private EventDispatcher $dispatcher;

    private WikiSpace $space;

    private WikiSpace $other;

    private TestUserEntity $ana;

    private WikiUserRef $actor;

    /** @var list<string> */
    private array $events = [];

    /** @var list<WikiImportFinishedEvent> */
    private array $finished = [];

    private string $dir;

    protected function setUp(): void
    {
        $this->em         = WikiTestDatabase::create(creatorOnly: true);
        $this->runner     = new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0);
        $this->dispatcher = new EventDispatcher();
        foreach ([WikiEvents::PAGE_SAVED, WikiEvents::PAGE_CREATED, WikiEvents::PAGE_WRITTEN, WikiEvents::ATTACHMENT_UPLOADED] as $name) {
            $this->dispatcher->addListener($name, function () use ($name): void {
                $this->events[] = $name;
            });
        }
        $this->dispatcher->addListener(WikiEvents::IMPORT_FINISHED, function (WikiImportFinishedEvent $event): void {
            $this->finished[] = $event;
        });
        $this->ana   = new TestUserEntity('u-ana');
        $this->space = new WikiSpace('docs', 'Docs', WikiSpaceOwnerScope::Team, 'team-1');
        $this->other = new WikiSpace('docs', 'Docs of another tenant', WikiSpaceOwnerScope::Team, 'team-9');
        foreach ([$this->ana, $this->space, $this->other] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->actor = WikiUserRefs::fromUser($this->ana);
        $this->dir   = sys_get_temp_dir() . '/wiki-import-' . uniqid('', true);
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    public function testTheSwitchAndTheDefaultPolicyRefuse(): void
    {
        $this->assertRefused(WikiImportException::IMPORT_DISABLED, fn (): WikiImportSession => $this->importer(enabled: false)->begin($this->start()));
        $this->assertRefused(WikiImportException::IMPORT_FORBIDDEN, fn (): WikiImportSession => $this->importer(policy: new DenyingWikiImportPolicy())->begin($this->start()));
        $this->assertRefused(WikiImportException::SPACE_NOT_FOUND, fn (): WikiImportSession => $this->importer()->begin(new WikiImportStart('00000000-0000-4000-8000-000000000000', 'clickup', $this->actor)));
        $this->assertRefused(WikiImportException::SPACE_NOT_FOUND, fn (): WikiImportSession => $this->importer()->begin(new WikiImportStart('', 'clickup')));
    }

    public function testThePolicyIsAskedOnEveryCallWithTheSpaceAndTheSource(): void
    {
        $asked   = [];
        $allowed = true;
        $policy  = $this->policy(static function (?WikiUserRef $actor, WikiSpaceSnapshot $space, string $source) use (&$asked, &$allowed): bool {
            $asked[] = ($actor?->id ?? '-') . '@' . $space->ownerScopeId . ':' . $source;

            return $allowed;
        });
        $importer = $this->importer(policy: $policy);
        $session  = $importer->begin($this->start());
        self::assertSame($this->space->getId(), $session->spaceId);
        self::assertSame('clickup', $session->source);
        self::assertSame('ClickUp import', $session->label);
        self::assertSame(36, strlen($session->sessionKey));

        $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'Body'));
        $allowed = false;
        $this->assertRefused(WikiImportException::IMPORT_FORBIDDEN, static fn (): WikiImportPageResult => $importer->upsertPage($session, new WikiImportPage('doc-2', 'Other', 'Body')));
        $this->assertRefused(WikiImportException::IMPORT_FORBIDDEN, static fn (): WikiImportReport => $importer->finish($session));
        $this->assertRefused(WikiImportException::IMPORT_FORBIDDEN, static fn (): ?\Nowo\WikiBundle\Import\Model\WikiImportPageRef => $importer->resolve($session, 'doc-1'));
        self::assertSame(['u-ana@team-1:clickup', 'u-ana@team-1:clickup', 'u-ana@team-1:clickup', 'u-ana@team-1:clickup', 'u-ana@team-1:clickup'], $asked);
        self::assertSame(1, $this->countRows(WikiPage::class));
    }

    public function testAReadOnlyOrCreatorOnlySpaceIsRefused(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());

        $this->space->changeArchived(true);
        $this->em->flush();
        $this->assertRefused(WikiImportException::SPACE_READ_ONLY, fn (): WikiImportSession => $importer->begin($this->start()));
        $this->assertRefused(WikiImportException::SPACE_READ_ONLY, static fn (): WikiImportPageResult => $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'Body')));
        self::assertNull($importer->resolve($session, 'doc-1'), 'resolve() reads an archived space.');
        $this->space->changeArchived(false);

        $this->space->recordCreator('u-bob');
        $this->space->changeCreatorOnly(true);
        $this->em->flush();
        $this->assertRefused(WikiImportException::IMPORT_FORBIDDEN, fn (): WikiImportSession => $importer->begin($this->start()));
        $this->assertRefused(WikiImportException::IMPORT_FORBIDDEN, fn (): WikiImportSession => $importer->begin(new WikiImportStart($this->space->getId(), 'clickup')));
    }

    public function testASpaceArchivedBetweenTheCheckAndTheWriteIsRefusedUnderItsLock(): void
    {
        $archive = false;
        $policy  = $this->policy(function () use (&$archive): bool {
            if ($archive) {
                $this->em->getConnection()->executeStatement('UPDATE wiki_spaces SET archived_at = updated_at WHERE id = ?', [$this->space->getId()]);
            }

            return true;
        });
        $importer = $this->importer(policy: $policy);
        $session  = $importer->begin($this->start());
        $archive  = true;

        $this->assertRefused(WikiImportException::SPACE_READ_ONLY, static fn (): WikiImportPageResult => $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'Body')));
        $this->assertRefused(WikiImportException::SPACE_READ_ONLY, static fn (): WikiImportReport => $importer->finish($session));
        self::assertSame(0, $this->countRows(WikiPage::class));
    }

    public function testAnUpsertCreatesOnceAndUpdatesOnlyANewerSourcePage(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $created  = new DateTimeImmutable('2024-03-01 10:00:00');
        $updated  = new DateTimeImmutable('2024-03-05 12:00:00');
        $page     = new WikiImportPage('doc-1', 'Roadmap', "# Plan\n\n<script>alert(1)</script>\n\nText", null, 0, $created, $updated, WikiImportAuthor::guest('u-77', 'Ana Pérez'), ['protected'], ['url' => 'https://app.clickup.com/d/abc', 'v' => 3]);

        $first = $importer->upsertPage($session, $page);

        self::assertSame(WikiImportPageResult::CREATED, $first->outcome);
        self::assertFalse($first->parentPending);
        self::assertSame(['protected'], $first->ignoredFlags);
        self::assertNull($first->url, 'No router: no URL.');
        $wiki = $this->page($first->pageId);
        self::assertSame('roadmap', $wiki->getSlug());
        self::assertSame($created->format('c'), $wiki->getCreatedAt()->format('c'));
        self::assertSame($updated->format('c'), $wiki->getUpdatedAt()->format('c'));
        $revision = $wiki->getCurrentRevision();
        self::assertInstanceOf(WikiPageRevision::class, $revision);
        self::assertTrue($revision->isMarkdown());
        self::assertStringNotContainsString('<script', $revision->getContentHtml(), 'The renderer and sanitiser of every save.');
        self::assertSame($updated->format('c'), $revision->getCreatedAt()->format('c'));
        self::assertNull($revision->getAuthor(), 'A guest has no account here.');
        self::assertSame('cli', $revision->getChannel());
        self::assertSame('Ana Pérez (clickup)', $revision->getActorLabel());
        self::assertStringContainsString('Text', (string) $revision->getContentText(), 'The search text, as for any save.');
        self::assertSame([WikiEvents::PAGE_WRITTEN], $this->events, 'No page.saved / page.created: nothing announces an import.');
        self::assertSame(['url' => 'https://app.clickup.com/d/abc', 'v' => 3], $importer->resolve($session, 'doc-1')?->meta);

        // The same source time and the same import: nothing written.
        $again = $importer->upsertPage($session, $page);
        self::assertSame(WikiImportPageResult::UNCHANGED, $again->outcome);
        self::assertSame($first->pageId, $again->pageId);
        self::assertSame(1, $this->countRows(WikiPageRevision::class));
        // An older source time writes nothing, whatever the body says.
        self::assertSame(WikiImportPageResult::UNCHANGED, $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'Older', null, 0, $created, $created))->outcome);
        self::assertSame(1, $this->countRows(WikiPageRevision::class));

        // A newer source page: a revision by the mapped user.
        $newer = $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap 2025', 'New body', null, 0, $created, $updated->modify('+1 day'), WikiImportAuthor::user($this->actor)));
        self::assertSame(WikiImportPageResult::UPDATED, $newer->outcome);
        $wiki = $this->page($first->pageId);
        self::assertSame('Roadmap 2025', $wiki->getTitle());
        self::assertSame('roadmap', $wiki->getSlug(), 'The slug stays.');
        self::assertSame(2, $wiki->getCurrentRevision()?->getRevisionNumber());
        self::assertSame($updated->modify('+1 day')->format('c'), $wiki->getUpdatedAt()->format('c'));
        self::assertSame('u-ana', WikiUserRefs::fromUserOrNull($wiki->getCurrentRevision()->getAuthor())?->id);
        self::assertSame('ClickUp import', $wiki->getCurrentRevision()->getActorLabel());

        // Newer again with the same content: unchanged.
        self::assertSame(WikiImportPageResult::UNCHANGED, $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap 2025', 'New body', null, 0, null, $updated->modify('+2 days')))->outcome);

        $report = $importer->finish($session);
        self::assertSame(1, $report->count(WikiImportPageResult::CREATED), 'Audit ZQS-L1: within one session the outcome is never lowered.');
        self::assertSame(0, $report->count(WikiImportPageResult::UNCHANGED));
        self::assertSame(0, $report->count('parents_resolved'));
        self::assertSame([], $report->issues);
        self::assertCount(1, $this->finished);
        self::assertSame($report, $this->finished[0]->report);
        self::assertSame('u-ana', $this->finished[0]->actor?->id);

        $ref = $importer->resolve($session, 'doc-1');
        self::assertSame($first->pageId, $ref?->pageId);
        self::assertSame('roadmap', $ref->slug);
        self::assertSame([], $ref->meta, 'The meta map of the last upsert.');
        self::assertNull($importer->resolve($session, 'nope'));
        $this->assertRefused(WikiImportException::INVALID_EXTERNAL_ID, static fn (): ?\Nowo\WikiBundle\Import\Model\WikiImportPageRef => $importer->resolve($session, ' bad'));
    }

    public function testWithoutASourceTimeTheContentDecides(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin(new WikiImportStart($this->space->getId(), 'clickup', null, 'run-1'));
        self::assertSame('run-1', $session->sessionKey);

        $first = $importer->upsertPage($session, new WikiImportPage('doc-1', 'Notes', 'Body'));
        $wiki  = $this->page($first->pageId);
        self::assertNull($wiki->getCurrentRevision()?->getAuthor(), 'A console job without an author.');
        self::assertSame('clickup', $wiki->getCurrentRevision()->getActorLabel());
        self::assertSame(WikiImportPageResult::UNCHANGED, $importer->upsertPage($session, new WikiImportPage('doc-1', 'Notes', "Body\n\n"))->outcome, 'Normalised as every save.');
        self::assertSame(WikiImportPageResult::UPDATED, $importer->upsertPage($session, new WikiImportPage('doc-1', 'Notes', 'Other'))->outcome);

        // A resumed session (same key, another process) reports what the key did: the page it created.
        $resumed = $this->importer()->begin(new WikiImportStart($this->space->getId(), 'clickup', null, 'run-1'));
        self::assertSame(1, $this->importer()->finish($resumed)->count(WikiImportPageResult::CREATED));

        // Another session: an edit made in the wiki survives the same import; a changed import replaces it.
        $later = $this->importer()->begin(new WikiImportStart($this->space->getId(), 'clickup', null, 'run-2'));
        $this->pages()->saveRevision($this->page($first->pageId), 'Notes', 'Edited in the wiki', $this->ana, WikiPageRevision::FORMAT_MARKDOWN);
        self::assertSame(WikiImportPageResult::UNCHANGED, $importer->upsertPage($later, new WikiImportPage('doc-1', 'Notes', 'Other'))->outcome);
        self::assertStringContainsString('Edited in the wiki', (string) $this->page($first->pageId)->getCurrentRevision()?->getContentText());
        self::assertSame(WikiImportPageResult::UPDATED, $importer->upsertPage($later, new WikiImportPage('doc-1', 'Notes', 'Third'))->outcome);
        // Audit ZQS-v-M1: without a source time, a body among the imports already seen is not written again (a source
        // that goes back to an earlier body needs updatedAt to be re-applied).
        self::assertSame(WikiImportPageResult::UNCHANGED, $importer->upsertPage($later, new WikiImportPage('doc-1', 'Notes', 'Other'))->outcome);
        self::assertSame(1, $importer->finish($later)->count(WikiImportPageResult::UPDATED));
    }

    public function testChildrenBeforeParentsArePlacedByFinish(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());

        $child = $importer->upsertPage($session, new WikiImportPage('child', 'Child', 'c', 'parent', 3));
        self::assertTrue($child->parentPending);
        self::assertNull($this->page($child->pageId)->getParent(), 'Waits at the top level.');
        $parent = $importer->upsertPage($session, new WikiImportPage('parent', 'Parent', 'p'));
        $direct = $importer->upsertPage($session, new WikiImportPage('direct', 'Direct', 'd', 'parent', 1));
        self::assertFalse($direct->parentPending);
        self::assertSame($parent->pageId, $this->page($direct->pageId)->getParent()?->getId());
        self::assertSame(1, $this->page($direct->pageId)->getPosition());

        $report = $importer->finish($session);

        self::assertSame(1, $report->count('parents_resolved'));
        self::assertSame(3, $report->count(WikiImportPageResult::CREATED));
        $placed = $this->page($child->pageId);
        self::assertSame($parent->pageId, $placed->getParent()?->getId());
        self::assertSame(3, $placed->getPosition());
        self::assertSame(0, $importer->finish($session)->count('parents_resolved'), 'Nothing left to place.');
    }

    public function testFinishReportsMissingParentsAndCyclesAndSkipsArchivedPages(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $importer->upsertPage($session, new WikiImportPage('orphan', 'Orphan', 'o', 'never'));
        $a = $importer->upsertPage($session, new WikiImportPage('a', 'A', 'a', 'b'));
        $b = $importer->upsertPage($session, new WikiImportPage('b', 'B', 'b', 'a'));
        self::assertTrue($a->parentPending);
        self::assertFalse($b->parentPending, 'B goes under A at once.');
        $gone = $importer->upsertPage($session, new WikiImportPage('gone', 'Gone', 'g', 'never'));
        $page = $this->page($gone->pageId);
        $page->archive();
        $this->em->flush();

        $report = $importer->finish($session);

        $issues = array_map(static fn (WikiImportIssue $issue): string => $issue->externalId . ':' . $issue->reason, $report->issues);
        sort($issues);
        self::assertSame(['a:parent_cycle', 'orphan:parent_missing'], $issues);
        self::assertNull($this->page($a->pageId)->getParent());
        self::assertSame($a->pageId, $this->page($b->pageId)->getParent()?->getId());
    }

    public function testAnUpdateMovesThePageAndNeverIntoItsOwnSubTree(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $p1       = $importer->upsertPage($session, new WikiImportPage('p1', 'P1', 'x'));
        $p2       = $importer->upsertPage($session, new WikiImportPage('p2', 'P2', 'x'));
        $page     = $importer->upsertPage($session, new WikiImportPage('page', 'Page', 'x', 'p1'));
        $sub      = $importer->upsertPage($session, new WikiImportPage('sub', 'Sub', 'x', 'page'));

        $importer->upsertPage($session, new WikiImportPage('page', 'Page', 'x', 'p2', 4));
        self::assertSame($p2->pageId, $this->page($page->pageId)->getParent()?->getId());
        self::assertSame(4, $this->page($page->pageId)->getPosition());
        $importer->upsertPage($session, new WikiImportPage('page', 'Page', 'x'));
        self::assertNull($this->page($page->pageId)->getParent());

        $cycle = $importer->upsertPage($session, new WikiImportPage('page', 'Page', 'x', 'sub'));
        self::assertTrue($cycle->parentPending);
        self::assertNull($this->page($page->pageId)->getParent(), 'Left where it was.');
        self::assertSame($page->pageId, $this->page($sub->pageId)->getParent()?->getId());
        self::assertNotSame($p1->pageId, $p2->pageId);
    }

    public function testArchivedFlagAndPagesArchivedInTheWikiAreLeftAlone(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $archived = $importer->upsertPage($session, new WikiImportPage('old', 'Old', 'x', null, 0, null, new DateTimeImmutable('2023-01-01'), null, [WikiImportPage::FLAG_ARCHIVED]));
        self::assertSame(WikiImportPageResult::CREATED, $archived->outcome);
        self::assertTrue($this->page($archived->pageId)->isArchived());
        self::assertSame('2023-01-01', $this->page($archived->pageId)->getUpdatedAt()->format('Y-m-d'));

        $session = $importer->begin($this->start());
        $skipped = $importer->upsertPage($session, new WikiImportPage('old', 'Old', 'changed', null, 0, null, new DateTimeImmutable('2024-01-01')));
        self::assertSame(WikiImportPageResult::SKIPPED, $skipped->outcome);
        self::assertSame(1, $this->countRows(WikiPageRevision::class));
        self::assertSame(1, $importer->finish($session)->count(WikiImportPageResult::SKIPPED));
        self::assertNull($importer->resolve($session, 'old'), 'Audit ZQS-n3: an archived page is not a link target.');
    }

    public function testAPageDeletedForGoodIsImportedAgainAndSlugsStayUnique(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $first    = $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'x'));
        $twin     = $importer->upsertPage($session, new WikiImportPage('doc-2', 'Roadmap', 'x'));
        $symbols  = $importer->upsertPage($session, new WikiImportPage('doc-3', '¡¿!', 'x'));
        self::assertSame('roadmap-2', $this->page($twin->pageId)->getSlug());
        self::assertSame('page', $this->page($symbols->pageId)->getSlug());

        // Deleted for good outside the import (SQLite keeps the mapping; the servers cascade it).
        $this->em->getConnection()->executeStatement('UPDATE wiki_pages SET current_revision_id = NULL WHERE id = ?', [$first->pageId]);
        $this->em->getConnection()->executeStatement('DELETE FROM wiki_page_revisions WHERE page_id = ?', [$first->pageId]);
        $this->em->getConnection()->executeStatement('DELETE FROM wiki_pages WHERE id = ?', [$first->pageId]);
        $this->em->clear();
        $this->actor = WikiUserRefs::fromUser($this->em->find(TestUserEntity::class, 'u-ana') ?? throw new Exception('No user'));

        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        self::assertNull($importer->resolve($session, 'doc-1'));
        $again = $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'x'));
        self::assertSame(WikiImportPageResult::CREATED, $again->outcome);
        self::assertNotSame($first->pageId, $again->pageId);
        self::assertSame('roadmap', $this->page($again->pageId)->getSlug());
        self::assertSame(3, $this->countRows(WikiImportRef::class));
    }

    public function testTheHtmlEditorStoresTheConvertedMarkdownSanitised(): void
    {
        $importer = $this->importer(editor: 'tiptap');
        $session  = $importer->begin($this->start());

        $result   = $importer->upsertPage($session, new WikiImportPage('doc-1', 'Notes', "**bold** <img src=x onerror=alert(1)>\n\n[x](javascript:alert(1))"));
        $revision = $this->page($result->pageId)->getCurrentRevision();

        self::assertFalse($revision?->isMarkdown());
        self::assertStringContainsString('<strong>bold</strong>', $revision->getContentHtml());
        self::assertStringNotContainsString('onerror', $revision->getContentHtml());
        self::assertStringNotContainsString('javascript:', $revision->getContentHtml());
    }

    public function testInputLimits(): void
    {
        $importer = $this->importer(maxBytes: 1024);
        $session  = $importer->begin($this->start());

        $this->assertRefused(WikiImportException::INVALID_BODY, static fn (): WikiImportPageResult => $importer->upsertPage($session, new WikiImportPage('doc-1', 'Big', str_repeat('a', 1025))));
        $this->assertRefused(WikiImportException::INVALID_BODY, static fn (): WikiImportPageResult => $importer->upsertPage($session, new WikiImportPage('doc-1', 'Bad', "\xC3\x28")));
        $this->assertRefused(WikiImportException::INVALID_TIMESTAMP, static fn (): WikiImportPageResult => $importer->upsertPage($session, new WikiImportPage('doc-1', 'Later', 'x', null, 0, null, new DateTimeImmutable('+1 day'))));
        $this->assertRefused(WikiImportException::INVALID_TIMESTAMP, static fn (): WikiImportPageResult => $importer->upsertPage($session, new WikiImportPage('doc-1', 'Before', 'x', null, 0, new DateTimeImmutable('1960-01-01'))));
        self::assertSame(0, $this->countRows(WikiPage::class));
    }

    public function testFilesGoThroughTheAttachmentRulesOnceAndSilently(): void
    {
        $attachments = $this->attachments();
        $importer    = $this->importer(attachments: $attachments, urls: $this->urls());
        $session     = $importer->begin($this->start());
        $page        = $importer->upsertPage($session, new WikiImportPage('doc-1', 'Notes', 'x'));
        self::assertSame('/w/docs/notes', $page->url);
        $path = $this->dir . '/notes.txt';
        file_put_contents($path, 'plain text');

        $stored = $importer->attachFile($session, new WikiImportFile('file-1', 'doc-1', $path, 'notes.txt'));

        self::assertSame(WikiImportPageResult::CREATED, $stored->outcome);
        self::assertSame($page->pageId, $stored->pageId);
        self::assertSame('/w/docs/files/' . $stored->attachmentId, $stored->url);
        $again = $importer->attachFile($session, new WikiImportFile('file-1', 'doc-1', $path, 'notes.txt'));
        self::assertSame(WikiImportPageResult::UNCHANGED, $again->outcome);
        self::assertSame($stored->attachmentId, $again->attachmentId);
        self::assertSame(1, $this->countRows(WikiAttachment::class));
        self::assertNotContains(WikiEvents::ATTACHMENT_UPLOADED, $this->events);

        $this->assertRefused(WikiImportException::UNKNOWN_PAGE, static fn (): WikiImportFileResult => $importer->attachFile($session, new WikiImportFile('file-2', 'nope', $path, 'notes.txt')));
        file_put_contents($this->dir . '/image.exe', 'MZ');
        try {
            $importer->attachFile($session, new WikiImportFile('file-3', 'doc-1', $this->dir . '/image.exe', 'image.exe'));
            self::fail('Expected file_rejected.');
        } catch (WikiImportException $refused) {
            self::assertSame(WikiImportException::FILE_REJECTED, $refused->reason);
            self::assertSame('type_not_allowed', $refused->hostReason);
            self::assertSame(['reason' => 'file_rejected', 'hostReason' => 'type_not_allowed'], $refused->details());
        }

        // The attachment deleted in the wiki: stored again.
        $attachments->delete($this->em->find(WikiAttachment::class, (string) $stored->attachmentId) ?? throw new Exception('missing'));
        $back = $importer->attachFile($session, new WikiImportFile('file-1', 'doc-1', $path, 'notes.txt'));
        self::assertSame(WikiImportPageResult::CREATED, $back->outcome);
        self::assertNotSame($stored->attachmentId, $back->attachmentId);

        // A page archived in the wiki takes no file.
        $wiki = $this->page($page->pageId);
        $wiki->archive();
        $this->em->flush();
        $skipped = $importer->attachFile($session, new WikiImportFile('file-4', 'doc-1', $path, 'notes.txt'));
        self::assertSame(WikiImportPageResult::SKIPPED, $skipped->outcome);
        self::assertNull($skipped->attachmentId);

        $report = $importer->finish($session);
        self::assertSame(1, $report->count('files_created'), 'Audit ZQS-L1: created in this session, then unchanged, counts as created.');
        self::assertSame(0, $report->count('files_unchanged'));

        // Audit ZQS-n2: a local regular file only.
        $this->assertRefused(WikiImportException::INVALID_PATH, static fn (): WikiImportFileResult => $importer->attachFile($session, new WikiImportFile('file-5', 'doc-1', 'php://memory', 'notes.txt')));
        $this->assertRefused(WikiImportException::INVALID_PATH, fn (): WikiImportFileResult => $importer->attachFile($session, new WikiImportFile('file-5', 'doc-1', $this->dir . '/missing.txt', 'notes.txt')));
        $this->assertRefused(WikiImportException::INVALID_PATH, fn (): WikiImportFileResult => $importer->attachFile($session, new WikiImportFile('file-5', 'doc-1', $this->dir, 'notes.txt')));

        $this->assertRefused(WikiImportException::ATTACHMENTS_DISABLED, fn (): WikiImportFileResult => $this->importer()->attachFile($session, new WikiImportFile('file-1', 'doc-1', $path, 'notes.txt')));
    }

    public function testARewritePassWithTheSameSourceTimeIsStoredAndWikiEditsSurviveAnUnchangedSource(): void
    {
        // Audit ZQS-M1: the documented "rewrite links / file URLs and upsert again" with the same updatedAt.
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $at       = new DateTimeImmutable('2024-05-01 09:00:00');
        $target   = $importer->upsertPage($session, new WikiImportPage('target', 'Target', 'x', null, 0, $at, $at));
        $source   = $importer->upsertPage($session, new WikiImportPage('source', 'Source', 'See [Target](https://app.clickup.com/d/target)', null, 0, $at, $at));

        $link    = '[[wiki:' . $importer->resolve($session, 'target')?->pageId . ']]';
        $rewrite = $importer->upsertPage($session, new WikiImportPage('source', 'Source', 'See ' . $link, null, 0, $at, $at));
        self::assertSame(WikiImportPageResult::UPDATED, $rewrite->outcome, 'What this call did.');
        self::assertSame(2, $this->page($source->pageId)->getCurrentRevision()?->getRevisionNumber(), 'The rewrite pass is stored.');
        self::assertStringContainsString($target->pageId, (string) $this->page($source->pageId)->getCurrentRevision()?->getContentMarkdown());
        self::assertSame(WikiImportPageResult::UNCHANGED, $importer->upsertPage($session, new WikiImportPage('source', 'Source', 'See ' . $link, null, 0, $at, $at))->outcome);
        self::assertSame(2, $importer->finish($session)->count(WikiImportPageResult::CREATED), 'Both still count as created by the session (ZQS-L1).');

        // A later run of the unchanged source keeps an edit made in the wiki.
        $next = $importer->begin($this->start());
        $this->pages()->saveRevision($this->page($source->pageId), 'Source', 'Edited in the wiki', $this->ana, WikiPageRevision::FORMAT_MARKDOWN);
        self::assertSame(WikiImportPageResult::UNCHANGED, $importer->upsertPage($next, new WikiImportPage('source', 'Source', 'See ' . $link, null, 0, $at, $at))->outcome);
        self::assertStringContainsString('Edited in the wiki', (string) $this->page($source->pageId)->getCurrentRevision()?->getContentMarkdown());
        $report = $importer->finish($next);
        self::assertSame(1, $report->count(WikiImportPageResult::UNCHANGED));
        self::assertSame(0, $report->count(WikiImportPageResult::CREATED));
    }

    public function testARawThenRewriteRunRepeatedOnAnUnchangedSourceWritesNothing(): void
    {
        // Audit ZQS-v-M1: every run sends the raw body first and the rewritten body second, with the same updatedAt.
        $importer = $this->importer();
        $at       = new DateTimeImmutable('2024-05-01 09:00:00');
        $raw      = new WikiImportPage('doc-1', 'Notes', 'See https://app.clickup.com/d/other', null, 0, $at, $at);
        $final    = new WikiImportPage('doc-1', 'Notes', 'See [[wiki:other]]', null, 0, $at, $at);

        $first = $importer->begin($this->start());
        $id    = $importer->upsertPage($first, $raw)->pageId;
        self::assertSame(WikiImportPageResult::UPDATED, $importer->upsertPage($first, $final)->outcome);
        $importer->finish($first);
        self::assertSame(2, $this->page($id)->getCurrentRevision()?->getRevisionNumber());

        // The next runs: no new revision, and an edit made in the wiki survives both passes.
        $this->pages()->saveRevision($this->page($id), 'Notes', 'Edited in the wiki', $this->ana, WikiPageRevision::FORMAT_MARKDOWN);
        foreach (['run-2', 'run-3'] as $key) {
            $run = $importer->begin(new WikiImportStart($this->space->getId(), 'clickup', null, $key));
            self::assertSame(WikiImportPageResult::UNCHANGED, $importer->upsertPage($run, $raw)->outcome, $key . ' raw pass');
            self::assertSame(WikiImportPageResult::UNCHANGED, $importer->upsertPage($run, $final)->outcome, $key . ' rewrite pass');
            $report = $importer->finish($run);
            self::assertSame(1, $report->count(WikiImportPageResult::UNCHANGED), $key);
            self::assertSame(0, $report->count(WikiImportPageResult::UPDATED), $key);
        }
        self::assertSame(3, $this->page($id)->getCurrentRevision()?->getRevisionNumber(), 'Only the wiki edit was added.');
        self::assertSame('Edited in the wiki', $this->page($id)->getCurrentRevision()?->getContentMarkdown());
        self::assertCount(2, $this->ref('doc-1')->getImportHashes());

        // A newer source time writes and starts a new list; the passes of the old time are forgotten.
        $later = $at->modify('+1 hour');
        $run   = $importer->begin(new WikiImportStart($this->space->getId(), 'clickup', null, 'run-4'));
        self::assertSame(WikiImportPageResult::UPDATED, $importer->upsertPage($run, new WikiImportPage('doc-1', 'Notes', 'See [[wiki:other]]', null, 0, $at, $later))->outcome);
        self::assertCount(1, $this->ref('doc-1')->getImportHashes());
        self::assertSame('See [[wiki:other]]', $this->page($id)->getCurrentRevision()?->getContentMarkdown());

        // At most MAX_IMPORT_HASHES are kept for one time: the oldest is dropped first.
        for ($i = 0; $i < WikiImportRef::MAX_IMPORT_HASHES + 2; ++$i) {
            $importer->upsertPage($run, new WikiImportPage('doc-1', 'Notes', 'Pass ' . $i, null, 0, $at, $later));
        }
        $hashes = $this->ref('doc-1')->getImportHashes();
        self::assertCount(WikiImportRef::MAX_IMPORT_HASHES, $hashes);
        self::assertSame(hash('sha256', 'Notes' . "\0" . WikiPageRevision::FORMAT_MARKDOWN . "\0" . 'Pass ' . (WikiImportRef::MAX_IMPORT_HASHES + 1)), $hashes[WikiImportRef::MAX_IMPORT_HASHES - 1]);
        self::assertSame(WikiImportPageResult::UNCHANGED, $importer->upsertPage($run, new WikiImportPage('doc-1', 'Notes', 'Pass 2', null, 0, $at, $later))->outcome);
        self::assertSame(WikiImportPageResult::UPDATED, $importer->upsertPage($run, new WikiImportPage('doc-1', 'Notes', 'Pass 0', null, 0, $at, $later))->outcome, 'Dropped from the list.');
        $importer->finish($run);
    }

    public function testAPageMovesOnlyWhenTheSourcePlacementChangesAndWithinTheDepthLimit(): void
    {
        // Audit ZQS-L2.
        $importer = $this->importer(maxDepth: 2);
        $session  = $importer->begin($this->start());
        $p1       = $importer->upsertPage($session, new WikiImportPage('p1', 'P1', 'x'));
        $page     = $importer->upsertPage($session, new WikiImportPage('page', 'Page', 'x', 'p1', 2));
        self::assertSame($p1->pageId, $this->page($page->pageId)->getParent()?->getId());

        // Moved in the wiki: an unchanged source leaves it there.
        $wiki = $this->page($page->pageId);
        $wiki->moveTo(null, 7);
        $this->em->flush();
        $importer->upsertPage($session, new WikiImportPage('page', 'Page', 'x', 'p1', 2));
        self::assertNull($this->page($page->pageId)->getParent());
        self::assertSame(7, $this->page($page->pageId)->getPosition());
        // The source placement changed: moved.
        $importer->upsertPage($session, new WikiImportPage('page', 'Page', 'x', 'p1', 5));
        self::assertSame($p1->pageId, $this->page($page->pageId)->getParent()?->getId());
        self::assertSame(5, $this->page($page->pageId)->getPosition());

        // Level 3 is too deep: the page waits at the top level and finish() reports it.
        $deep = $importer->upsertPage($session, new WikiImportPage('deep', 'Deep', 'x', 'page'));
        self::assertTrue($deep->parentPending);
        self::assertNull($this->page($deep->pageId)->getParent());
        // A page with a sub-page may not go under a page of level 2 either.
        $tree  = $importer->upsertPage($session, new WikiImportPage('tree', 'Tree', 'x'));
        $leaf  = $importer->upsertPage($session, new WikiImportPage('leaf', 'Leaf', 'x', 'tree'));
        $moved = $importer->upsertPage($session, new WikiImportPage('tree', 'Tree', 'x', 'p1'));
        self::assertTrue($moved->parentPending);
        self::assertNull($this->page($tree->pageId)->getParent());
        self::assertSame($tree->pageId, $this->page($leaf->pageId)->getParent()?->getId());

        $issues = array_map(static fn (WikiImportIssue $issue): string => $issue->externalId . ':' . $issue->reason, $importer->finish($session)->issues);
        sort($issues);
        self::assertSame(['deep:too_deep', 'tree:too_deep'], $issues);
    }

    public function testAFileIsCheckedAgainstTheSpaceAndPageInsideTheUnitThatStoresIt(): void
    {
        // Audit ZQS-L4: the scanner runs before the unit; what it changes is seen under the locks.
        $scanner = new class implements WikiAttachmentScannerInterface {
            public ?Closure $during = null;

            public function scan(string $path, string $mimeType, string $originalName): ?string
            {
                if ($this->during instanceof Closure) {
                    ($this->during)();
                }

                return null;
            }
        };
        $importer = $this->importer(attachments: $this->attachments($scanner));
        $session  = $importer->begin($this->start());
        $page     = $importer->upsertPage($session, new WikiImportPage('doc-1', 'Notes', 'x'));
        $path     = $this->dir . '/notes.txt';
        file_put_contents($path, 'plain text');
        $files = fn (): int => count(glob($this->dir . '/store/*/*') ?: []);

        $scanner->during = fn (): int|string => $this->em->getConnection()->executeStatement('UPDATE wiki_pages SET archived_at = ? WHERE id = ?', ['2024-01-01 00:00:00', $page->pageId]);
        $skipped         = $importer->attachFile($session, new WikiImportFile('file-1', 'doc-1', $path, 'notes.txt'));
        self::assertSame(WikiImportPageResult::SKIPPED, $skipped->outcome);
        self::assertSame(0, $this->countRows(WikiAttachment::class));
        self::assertSame(1, $this->countRows(WikiImportRef::class), 'No file mapping.');
        self::assertSame(0, $files(), 'The stored bytes are deleted.');

        $this->em->getConnection()->executeStatement('UPDATE wiki_pages SET archived_at = NULL WHERE id = ?', [$page->pageId]);
        $this->em->refresh($this->page($page->pageId));
        $scanner->during = fn (): int|string => $this->em->getConnection()->executeStatement('UPDATE wiki_spaces SET archived_at = ? WHERE id = ?', ['2024-01-01 00:00:00', $this->space->getId()]);
        $this->assertRefused(WikiImportException::SPACE_READ_ONLY, static fn (): WikiImportFileResult => $importer->attachFile($session, new WikiImportFile('file-1', 'doc-1', $path, 'notes.txt')));
        self::assertSame(0, $this->countRows(WikiAttachment::class));
        self::assertSame(0, $files());

        // The page deleted for good meanwhile.
        $this->em->getConnection()->executeStatement('UPDATE wiki_spaces SET archived_at = NULL WHERE id = ?', [$this->space->getId()]);
        $scanner->during = function () use ($page): void {
            $connection = $this->em->getConnection();
            $connection->executeStatement('UPDATE wiki_pages SET current_revision_id = NULL WHERE id = ?', [$page->pageId]);
            $connection->executeStatement('DELETE FROM wiki_import_refs WHERE page_id = ?', [$page->pageId]);
            $connection->executeStatement('DELETE FROM wiki_page_revisions WHERE page_id = ?', [$page->pageId]);
            $connection->executeStatement('DELETE FROM wiki_pages WHERE id = ?', [$page->pageId]);
        };
        $this->assertRefused(WikiImportException::UNKNOWN_PAGE, static fn (): WikiImportFileResult => $importer->attachFile($session, new WikiImportFile('file-1', 'doc-1', $path, 'notes.txt')));
        self::assertSame(0, $this->countRows(WikiAttachment::class));
        self::assertSame(0, $files());
    }

    public function testGuestLabelsAlwaysKeepTheirSourceAndSlugsTakeTheNextSuffix(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());

        // Audit ZQS-L5: a long guest name is shortened, " (clickup)" stays.
        $guest = $importer->upsertPage($session, new WikiImportPage('doc-1', 'Notes', 'x', author: WikiImportAuthor::guest('u-1', str_repeat('Ñ', 119))));
        $label = (string) $this->page($guest->pageId)->getCurrentRevision()?->getActorLabel();
        self::assertSame(120, mb_strlen($label));
        self::assertStringEndsWith(' (clickup)', $label);

        // Audit ZQS-L8: one more than the largest suffix taken; look-alike slugs do not count.
        foreach (['roadmap', 'roadmap-9', 'roadmap-x', 'roadmap-2025-plan'] as $slug) {
            $this->em->persist(new WikiPage($this->space, $slug, 'Taken'));
        }
        $this->em->flush();
        self::assertSame('roadmap-10', $this->page($importer->upsertPage($session, new WikiImportPage('doc-2', 'Roadmap', 'x'))->pageId)->getSlug());
        self::assertSame('plan', $this->page($importer->upsertPage($session, new WikiImportPage('doc-3', 'Plan', 'x'))->pageId)->getSlug());
    }

    public function testConflictsAreRetriedOnceThenAnsweredWithCONFLICT001(): void
    {
        $failures = [
            new UniqueConstraintViolationException(new class('duplicate') extends Exception implements DriverException {
                public function getSQLState(): string
                {
                    return '23000';
                }
            }, null),
            new TransientStorageFailure(7),
        ];
        foreach ($failures as $failure) {
            $calls  = 0;
            $events = new EventDispatcher();
            $events->addListener(WikiEvents::PAGE_WRITTEN, static function () use ($failure, &$calls): never {
                ++$calls;

                throw $failure;
            });
            $importer = $this->importer(pageEvents: $events);
            $session  = $importer->begin($this->start());
            try {
                $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'x'));
                self::fail('Expected a conflict.');
            } catch (WikiImportException $conflict) {
                self::assertSame(WikiImportException::CONFLICT, $conflict->reason);
                self::assertSame($failure instanceof TransientStorageFailure ? 7 : 1, $conflict->retryAfterSeconds);
                self::assertStringContainsString('CONFLICT_001', $conflict->getMessage());
                self::assertSame(2, $calls, 'Run once more, then answered.');
            }
        }
        self::assertSame(0, $this->countRows(WikiPage::class));

        // Audit ZQS-L6: inside a transaction the host holds, answered at once (its own runner decides).
        $calls  = 0;
        $events = new EventDispatcher();
        $events->addListener(WikiEvents::PAGE_WRITTEN, static function () use (&$calls): never {
            ++$calls;

            throw new TransientStorageFailure(3);
        });
        $importer = $this->importer(pageEvents: $events);
        $session  = $importer->begin($this->start());
        $this->em->getConnection()->beginTransaction();
        try {
            $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'x'));
            self::fail('Expected a conflict.');
        } catch (WikiImportException $conflict) {
            self::assertSame(WikiImportException::CONFLICT, $conflict->reason);
            self::assertSame(3, $conflict->retryAfterSeconds);
            self::assertSame(1, $calls, 'Not replayed inside the host transaction.');
        } finally {
            $this->em->getConnection()->rollBack();
        }
    }

    public function testFinishIndexesTheBacklinksOfTheSessionsPages(): void
    {
        $importer = $this->importer(backlinks: new WikiPageReferenceIndex($this->runner, new WikiMarkdownReferenceExtractor()));
        $session  = $importer->begin($this->start());
        $target   = $importer->upsertPage($session, new WikiImportPage('target', 'Target', 'x'));
        $importer->upsertPage($session, new WikiImportPage('source', 'Source', 'See [[wiki:' . $target->pageId . ']]'));
        self::assertSame(0, $this->countRows(WikiPageReference::class), 'No page.saved listener ran.');

        $importer->finish($session);

        self::assertSame(1, $this->countRows(WikiPageReference::class));
    }

    public function testTheSpacePurgeTakesTheMappings(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'x'));
        $tables = ['comments' => false, 'trash' => false, 'history_timeline' => false, 'collaboration' => false, 'favourites' => false, 'recents' => false, 'backlinks' => false, 'api_idempotency' => false, 'import_refs' => true];
        $purger = new WikiSpacePurger($this->runner, $tables);

        $purger->batch($this->space->getId(), 10);
        self::assertSame(0, $this->countRows(WikiImportRef::class));
        self::assertTrue($purger->batch($this->space->getId(), 10)->spaceDeleted);
        $this->em->clear();
        self::assertNull($this->em->find(WikiSpace::class, $this->space->getId()));
    }

    public function testMappingsAreKeptPerSpace(): void
    {
        $importer = $this->importer();
        $one      = $importer->upsertPage($importer->begin($this->start()), new WikiImportPage('doc-1', 'Roadmap', 'x'));
        $two      = $importer->upsertPage($importer->begin(new WikiImportStart($this->other->getId(), 'clickup', $this->actor)), new WikiImportPage('doc-1', 'Roadmap', 'x'));

        self::assertSame(WikiImportPageResult::CREATED, $two->outcome, 'Another tenant\'s space: its own mapping.');
        self::assertNotSame($one->pageId, $two->pageId);
        $ref = $this->em->getRepository(WikiImportRef::class)->findOneBy(['externalId' => 'doc-1', 'space' => $this->other->getId()]);
        self::assertInstanceOf(WikiImportRef::class, $ref);
        self::assertSame($this->other->getId(), $ref->getSpace()->getId());
        self::assertSame(WikiImportRef::KIND_PAGE, $ref->getKind());
        self::assertNull($ref->getAttachmentId());
        self::assertNull($ref->getSourceUpdatedAt());
        self::assertSame(0, $ref->getPosition());
        self::assertSame(WikiImportPageResult::CREATED, $ref->getOutcome());
        self::assertSame(36, strlen($ref->getSessionKey()));
        self::assertInstanceOf(DateTimeImmutable::class, $ref->getUpdatedAt());
    }

    private function start(): WikiImportStart
    {
        return new WikiImportStart($this->space->getId(), 'clickup', $this->actor, null, 'ClickUp import');
    }

    private function importer(
        bool $enabled = true,
        ?WikiImportPolicyInterface $policy = null,
        string $editor = 'markdown',
        ?WikiAttachmentService $attachments = null,
        ?WikiPageReferenceIndex $backlinks = null,
        ?WikiPageRepositoryInterface $pageRepository = null,
        int $maxBytes = 8388608,
        ?WikiImportUrls $urls = null,
        ?EventDispatcher $pageEvents = null,
        int $maxDepth = 10,
    ): WikiImporter {
        return new WikiImporter(
            $enabled,
            $policy ?? $this->policy(static fn (): bool => true),
            $this->runner,
            LoadReadinessFactory::pages($this->em, $pageEvents ?? $this->dispatcher),
            $pageRepository ?? new DoctrineOrmWikiPageRepository($this->em),
            new WikiSlugger(),
            new WikiSpaceCreatorOnlyPolicy(new DoctrineOrmWikiSpaceRepository($this->em), new WikiCreatorOnlyViewer(new WikiUserClassPolicy(TestUserEntity::class))),
            $this->dispatcher,
            $urls ?? new WikiImportUrls(),
            $editor,
            $maxBytes,
            new WikiMarkdownConverter(),
            $attachments,
            $backlinks,
            $maxDepth,
        );
    }

    private function pages(): WikiPageService
    {
        return LoadReadinessFactory::pages($this->em, $this->dispatcher);
    }

    private function policy(Closure $decide): WikiImportPolicyInterface
    {
        return new class($decide) implements WikiImportPolicyInterface {
            public function __construct(private readonly Closure $decide)
            {
            }

            public function mayImport(?WikiUserRef $actor, WikiSpaceSnapshot $space, string $source): bool
            {
                return (bool) ($this->decide)($actor, $space, $source);
            }
        };
    }

    private function attachments(?WikiAttachmentScannerInterface $scanner = null): WikiAttachmentService
    {
        $limits = new class implements WikiAttachmentLimitsProviderInterface {
            public function limits(WikiSpace $space): WikiAttachmentLimits
            {
                return new WikiAttachmentLimits(1_000_000, 10_000_000, ['txt' => ['text/plain']]);
            }
        };

        return LoadReadinessFactory::make(WikiAttachmentService::class, [
            'attachmentRepository' => new DoctrineOrmWikiAttachmentRepository($this->em),
            'storage'              => new LocalWikiAttachmentStorage($this->dir . '/store'),
            'scanner'              => $scanner ?? new class implements WikiAttachmentScannerInterface {
                public function scan(string $path, string $mimeType, string $originalName): ?string
                {
                    return null;
                }
            },
            'limitsProvider'  => $limits,
            'eventDispatcher' => $this->dispatcher,
            'runner'          => $this->runner,
        ]);
    }

    private function urls(): WikiImportUrls
    {
        $generator = new class implements UrlGeneratorInterface {
            private RequestContext $context;

            public function __construct()
            {
                $this->context = new RequestContext();
            }

            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return $name === 'view' ? '/w/' . $parameters['spaceSlug'] . '/' . $parameters['pageSlug'] : '/w/' . $parameters['spaceSlug'] . '/files/' . $parameters['attachmentId'];
            }

            public function setContext(RequestContext $context): void
            {
                $this->context = $context;
            }

            public function getContext(): RequestContext
            {
                return $this->context;
            }
        };

        return new WikiImportUrls($generator, ['page_view' => ['path' => '/', 'name' => 'view'], 'attachment_download' => ['path' => '/', 'name' => 'file']]);
    }

    private function ref(string $externalId): WikiImportRef
    {
        $ref = $this->em->getRepository(WikiImportRef::class)->findOneBy(['space' => $this->space, 'source' => 'clickup', 'kind' => WikiImportRef::KIND_PAGE, 'externalId' => $externalId]) ?? throw new Exception('No mapping ' . $externalId);
        $this->em->refresh($ref);

        return $ref;
    }

    private function page(string $id): WikiPage
    {
        $page = $this->em->find(WikiPage::class, $id) ?? throw new Exception('No page ' . $id);
        $this->em->refresh($page);

        return $page;
    }

    /**
     * @param class-string $class
     */
    private function countRows(string $class): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(x.id)')->from($class, 'x')->getQuery()->getSingleScalarResult();
    }

    private function assertRefused(string $reason, Closure $call): void
    {
        try {
            $call();
            self::fail('Expected the refusal ' . $reason . '.');
        } catch (WikiImportException $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $entry) {
            is_dir($entry) ? $this->removeDir($entry) : unlink($entry);
        }
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }
}
