<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Nowo\WikiBundle\Entity\WikiImportRef;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Import\DenyingWikiImportPolicy;
use Nowo\WikiBundle\Import\Model\WikiImportPage;
use Nowo\WikiBundle\Import\Model\WikiImportRefCursor;
use Nowo\WikiBundle\Import\Model\WikiImportRefRecord;
use Nowo\WikiBundle\Import\Model\WikiImportRefSummary;
use Nowo\WikiBundle\Import\Model\WikiImportStart;
use Nowo\WikiBundle\Import\WikiImporter;
use Nowo\WikiBundle\Import\WikiImportException;
use Nowo\WikiBundle\Import\WikiImportPolicyInterface;
use Nowo\WikiBundle\Import\WikiImportRefs;
use Nowo\WikiBundle\Interchange\Json\WikiImportUrls;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiSpaceRepository;
use Nowo\WikiBundle\Security\WikiCreatorOnlyViewer;
use Nowo\WikiBundle\Security\WikiSpaceCreatorOnlyPolicy;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\LoadReadinessFactory;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\User\WikiUserClassPolicy;
use Nowo\WikiBundle\Util\WikiSlugger;
use Nowo\WikiBundle\ValueObject\Uuid;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function count;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;

/**
 * 2.18 (#599): {@see WikiImportRefs} on SQLite and — through WIKI_TEST_DATABASE_URL — MySQL, MariaDB and PostgreSQL:
 * the import revision recorded on create and update, "edited since import" (true, false, null for a pre-2.18 mapping,
 * true once the import's revision was pruned), keyset paging, the summary without pages in the trash, and forget():
 * its scope (page and file mappings of those pages only), failing closed (denied actor, port off, unknown space), no
 * locking read, and a re-import after it creating the mapping again.
 */
final class WikiImportRefsTest extends TestCase
{
    private EntityManager $em;

    private WikiTransactionRunner $runner;

    private WikiSpace $space;

    private WikiSpace $other;

    private TestUserEntity $ana;

    private WikiUserRef $actor;

    private RecordingLogger $sql;

    protected function setUp(): void
    {
        $this->sql    = new RecordingLogger();
        $this->em     = WikiTestDatabase::create($this->sql, creatorOnly: true);
        $this->runner = new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0);
        $this->ana    = new TestUserEntity('u-ana');
        $this->space  = new WikiSpace('docs', 'Docs', WikiSpaceOwnerScope::Team, 'team-1');
        $this->other  = new WikiSpace('docs', 'Docs of another tenant', WikiSpaceOwnerScope::Team, 'team-9');
        foreach ([$this->ana, $this->space, $this->other] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->actor = WikiUserRefs::fromUser($this->ana);
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->close();
    }

    public function testTheImportRevisionIsRecordedAndEditsAreSeen(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $created  = $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'Body', updatedAt: new DateTimeImmutable('2026-12-01 10:00:00')));
        $page     = $this->page($created->pageId);
        $ref      = $this->ref('doc-1');
        self::assertSame($page->getCurrentRevision()?->getId(), $ref->getImportRevisionId());

        $refs   = $this->refs();
        $record = $refs->pageRefs([$this->space->getId()], 'clickup')[0];
        self::assertFalse($record->editedSinceImport);
        self::assertSame('doc-1', $record->externalId);
        self::assertSame('Roadmap', $record->title);
        self::assertSame($page->getId(), $record->pageId);
        self::assertSame('clickup', $record->source);
        self::assertSame($this->space->getId(), $record->spaceId);
        self::assertSame($record->importRevisionId, $record->currentRevisionId);
        self::assertFalse($record->archived);
        self::assertFalse($record->trashed);
        self::assertSame('2026-12-01 10:00:00', $record->sourceUpdatedAt?->format('Y-m-d H:i:s'));
        self::assertSame([], $record->meta);

        // Edited in the wiki: a later revision is current.
        $this->edit($page, 2);
        self::assertTrue($refs->pageRefs([$this->space->getId()], 'clickup')[0]->editedSinceImport);

        // A newer source version is imported: the revision the update saved is the import's again.
        $updated = $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'Body v2', updatedAt: new DateTimeImmutable('2026-12-02 10:00:00'), meta: ['status' => 'done']));
        self::assertSame('updated', $updated->outcome);
        $record = $refs->pageRefs([$this->space->getId()], 'clickup')[0];
        self::assertFalse($record->editedSinceImport);
        self::assertSame($this->page($page->getId())->getCurrentRevision()?->getId(), $record->importRevisionId);
        self::assertSame(['status' => 'done'], $record->meta);

        // An upsert that writes nothing keeps the recorded revision.
        $revision = $record->importRevisionId;
        self::assertSame('unchanged', $importer->upsertPage($session, new WikiImportPage('doc-1', 'Roadmap', 'Body v2', updatedAt: new DateTimeImmutable('2026-12-02 10:00:00')))->outcome);
        self::assertSame($revision, $this->ref('doc-1')->getImportRevisionId());

        // The import's revision pruned from the history after an edit: still edited.
        $edit = $this->edit($this->page($page->getId()), 9);
        $this->em->getConnection()->executeStatement('DELETE FROM wiki_page_revisions WHERE id = ?', [$revision]);
        $record = $refs->pageRefs([$this->space->getId()], 'clickup')[0];
        self::assertTrue($record->editedSinceImport);
        self::assertSame($edit->getId(), $record->currentRevisionId);

        // A mapping written before 2.18: unknown.
        $this->em->getConnection()->executeStatement('UPDATE wiki_import_refs SET import_revision_id = NULL');
        $record = $refs->pageRefs([$this->space->getId()], 'clickup')[0];
        self::assertNull($record->editedSinceImport);
        self::assertNull($record->importRevisionId);
    }

    public function testPageRefsArePagedByKeysetAndFiltered(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $id) {
            $importer->upsertPage($session, new WikiImportPage('doc-' . $id, 'Page ' . $id, 'Body ' . $id, order: $i));
        }
        $otherSession = $importer->begin(new WikiImportStart($this->other->getId(), 'clickup', $this->actor));
        $importer->upsertPage($otherSession, new WikiImportPage('doc-x', 'Other tenant', 'Body'));
        $notion = $importer->begin(new WikiImportStart($this->space->getId(), 'notion', $this->actor));
        $importer->upsertPage($notion, new WikiImportPage('doc-n', 'From Notion', 'Body'));
        $refs   = $this->refs();
        $spaces = [$this->space->getId(), $this->other->getId()];

        $all = $refs->pageRefs($spaces, 'clickup', null, 500);
        self::assertCount(6, $all);
        $seen   = [];
        $cursor = null;
        do {
            $page = $refs->pageRefs($spaces, 'clickup', null, 2, $cursor);
            self::assertLessThanOrEqual(2, count($page));
            $seen   = array_merge($seen, $this->externalIds($page));
            $cursor = $page === [] ? null : WikiImportRefCursor::after($page[count($page) - 1]);
        } while ($page !== []);
        self::assertSame($this->externalIds($all), $seen);

        // Only the pages asked for; no space, no page or an empty list of pages: nothing.
        $some = $refs->pageRefs($spaces, 'clickup', [$all[1]->pageId, $all[4]->pageId]);
        self::assertSame([$all[1]->externalId, $all[4]->externalId], $this->externalIds($some));
        self::assertSame([], $refs->pageRefs([], 'clickup'));
        self::assertSame([], $refs->pageRefs($spaces, 'clickup', []));
        self::assertSame(['doc-n'], $this->externalIds($refs->pageRefs($spaces, 'notion')));
        self::assertSame([], $refs->pageRefs($spaces, 'other'));
        // The limit is clamped to 1..500.
        self::assertCount(1, $refs->pageRefs($spaces, 'clickup', null, 0));
        self::assertCount(6, $refs->pageRefs($spaces, 'clickup', null, 10_000));

        $this->assertRefused(WikiImportException::INVALID_SOURCE, static fn (): array => $refs->pageRefs($spaces, 'ClickUp'));
        $this->assertRefused(WikiImportException::IMPORT_DISABLED, fn (): array => $this->refs(enabled: false)->pageRefs($spaces, 'clickup'));
        $this->assertRefused(WikiImportException::IMPORT_DISABLED, fn (): array => $this->refs(enabled: false)->summary($spaces, 'clickup'));
    }

    public function testTheSummaryLeavesPagesInTheTrashOut(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $ids      = [];
        foreach (['a', 'b', 'c', 'd'] as $id) {
            $ids[$id] = $importer->upsertPage($session, new WikiImportPage('doc-' . $id, 'Page ' . $id, 'Body ' . $id))->pageId;
        }
        $this->edit($this->page($ids['b']), 2);
        $this->em->getConnection()->executeStatement('UPDATE wiki_import_refs SET import_revision_id = NULL WHERE external_id = ?', ['doc-c']);
        // doc-d in the trash (a trashed page is archived too).
        $trashed = $this->page($ids['d']);
        $trashed->archive();
        $this->em->persist(new WikiTrashEntry($trashed, Uuid::generate()->toString(), true, false, new DateTimeImmutable()));
        $this->em->flush();

        $summary = $this->refs()->summary([$this->space->getId(), $this->other->getId()], 'clickup');
        self::assertSame([$this->space->getId()], array_keys($summary));
        self::assertSame(3, $summary[$this->space->getId()]->pages);
        self::assertSame(1, $summary[$this->space->getId()]->edited);
        self::assertSame(1, $summary[$this->space->getId()]->unknown);
        self::assertSame([], $this->refs()->summary([], 'clickup'));
        self::assertSame([], $this->refs()->summary([$this->space->getId()], 'notion'));

        // The trashed page is still listed by pageRefs(), flagged; without the trash table nothing is told apart.
        $records = $this->refs()->pageRefs([$this->space->getId()], 'clickup', [$ids['d']]);
        self::assertTrue($records[0]->trashed);
        self::assertTrue($records[0]->archived);
        self::assertSame(4, $this->refs(trash: false)->summary([$this->space->getId()], 'clickup')[$this->space->getId()]->pages);
        $records = $this->refs(trash: false)->pageRefs([$this->space->getId()], 'clickup', [$ids['d']]);
        self::assertFalse($records[0]->trashed);
        self::assertTrue($records[0]->archived);
    }

    public function testForgetDeletesThePageAndFileMappingsOfThosePagesOnly(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $a        = $importer->upsertPage($session, new WikiImportPage('doc-a', 'A', 'Body'))->pageId;
        $b        = $importer->upsertPage($session, new WikiImportPage('doc-b', 'B', 'Body'))->pageId;
        $notion   = $importer->begin(new WikiImportStart($this->space->getId(), 'notion', $this->actor));
        $importer->upsertPage($notion, new WikiImportPage('doc-a', 'A from Notion', 'Body'));
        // File mappings of both pages (written as the port writes them).
        foreach (['file-a' => $a, 'file-b' => $b] as $external => $pageId) {
            $ref = new WikiImportRef($this->space, 'clickup', WikiImportRef::KIND_FILE, $external, $this->page($pageId), $session->sessionKey, 'created');
            $ref->attach(Uuid::generate()->toString());
            $this->em->persist($ref);
        }
        $this->em->flush();
        $refs  = $this->refs();
        $start = count($this->sql->sql());

        self::assertSame(2, $refs->forget($this->space->getId(), 'clickup', [$a, $a, '00000000-0000-4000-8000-000000000000'], $this->actor));
        self::assertSame(['doc-b', 'file-b'], $this->externalIdsOf('clickup'));
        self::assertSame(['doc-a'], $this->externalIdsOf('notion'));
        // The page stays; the file mappings of other pages stay.
        self::assertInstanceOf(WikiPage::class, $this->em->find(WikiPage::class, $a));
        self::assertSame(0, $refs->forget($this->space->getId(), 'clickup', [], $this->actor));
        self::assertSame(0, $refs->forget($this->space->getId(), 'clickup', [$a], $this->actor));
        // One unit, no locking read.
        $lines = array_slice($this->sql->sql(), $start);
        self::assertNotSame([], $lines);
        foreach ($lines as $line) {
            self::assertFalse(str_contains($line, 'FOR UPDATE'), $line);
        }

        // A re-import of the forgotten source page creates a new page and the mapping again.
        $again = $importer->upsertPage($session, new WikiImportPage('doc-a', 'A', 'Body'));
        self::assertSame('created', $again->outcome);
        self::assertNotSame($a, $again->pageId);
        self::assertSame(['doc-a', 'doc-b', 'file-b'], $this->externalIdsOf('clickup'));
        self::assertSame(1, $this->refs()->forget($this->space->getId(), 'clickup', [$again->pageId]));
    }

    public function testForgetFailsClosed(): void
    {
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $page     = $importer->upsertPage($session, new WikiImportPage('doc-a', 'A', 'Body'))->pageId;
        $denied   = $this->refs(policy: $this->policy(fn (?WikiUserRef $actor): bool => $actor?->id !== $this->actor->id));

        $this->assertRefused(WikiImportException::IMPORT_FORBIDDEN, fn (): int => $denied->forget($this->space->getId(), 'clickup', [$page], $this->actor));
        $this->assertRefused(WikiImportException::IMPORT_FORBIDDEN, fn (): int => $this->refs(policy: new DenyingWikiImportPolicy())->forget($this->space->getId(), 'clickup', [$page]));
        $this->assertRefused(WikiImportException::IMPORT_DISABLED, fn (): int => $this->refs(enabled: false)->forget($this->space->getId(), 'clickup', [$page], $this->actor));
        $this->assertRefused(WikiImportException::SPACE_NOT_FOUND, fn (): int => $this->refs()->forget('00000000-0000-4000-8000-000000000000', 'clickup', [$page], $this->actor));
        $this->assertRefused(WikiImportException::SPACE_NOT_FOUND, fn (): int => $this->refs()->forget('', 'clickup', [$page], $this->actor));
        $this->assertRefused(WikiImportException::INVALID_SOURCE, fn (): int => $this->refs()->forget($this->space->getId(), 'Click Up', [$page], $this->actor));
        // A creator-only space of someone else: refused like the import itself.
        $private = new WikiSpace('private', 'Private', WikiSpaceOwnerScope::Team, 'team-1');
        $private->recordCreator('u-someone-else');
        $private->changeCreatorOnly(true);
        $this->em->persist($private);
        $this->em->flush();
        $this->assertRefused(WikiImportException::IMPORT_FORBIDDEN, fn (): int => $this->refs()->forget($private->getId(), 'clickup', [$page], $this->actor));
        self::assertSame(['doc-a'], $this->externalIdsOf('clickup'));

        // The policy is asked with the actor, the space and the source.
        $asked = [];
        $this->refs(policy: $this->policy(static function (?WikiUserRef $actor, WikiSpaceSnapshot $space, string $source) use (&$asked): bool {
            $asked[] = [$actor?->id, $space->id, $source];

            return true;
        }))->forget($this->space->getId(), 'clickup', [$page], $this->actor);
        self::assertSame([[$this->actor->id, $this->space->getId(), 'clickup']], $asked);
    }

    /** A lock conflict of forget() answers `conflict` (CONFLICT_001), nothing deleted. */
    public function testALockConflictOfForgetIsAConflict(): void
    {
        if (WikiTestDatabase::isServer()) {
            self::markTestSkipped('SQLite simulation of a lock conflict.');
        }
        $importer = $this->importer();
        $page     = $importer->upsertPage($importer->begin($this->start()), new WikiImportPage('doc-a', 'A', 'Body'))->pageId;
        $this->em->getConnection()->executeStatement("CREATE TRIGGER wk_ref_locked BEFORE DELETE ON wiki_import_refs BEGIN SELECT RAISE(ABORT, 'database is locked'); END");

        try {
            $this->refs()->forget($this->space->getId(), 'clickup', [$page], $this->actor);
            self::fail('Expected the conflict.');
        } catch (WikiImportException $conflict) {
            self::assertSame(WikiImportException::CONFLICT, $conflict->reason);
            self::assertSame(1, $conflict->retryAfterSeconds);
        }
        self::assertSame(['doc-a'], $this->externalIdsOf('clickup'));
    }

    /**
     * REQ-SEC-006 (simulated on SQLite with a case-folding `source`, as a folding collation on a server would match): a
     * mapping of a look-alike source is never listed or counted. The summary aggregates in SQL, so a space that held
     * both spellings would be one group: it relies on the binary collation of the exact-key columns, as every count.
     */
    public function testALookAlikeSourceIsNeverListedOrCounted(): void
    {
        if (WikiTestDatabase::isServer()) {
            self::markTestSkipped('SQLite simulation of a folding collation.');
        }
        $importer = $this->importer();
        $importer->upsertPage($importer->begin($this->start()), new WikiImportPage('doc-a', 'A', 'Body'));
        $connection = $this->em->getConnection();
        $create     = (string) $connection->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'wiki_import_refs'");
        self::assertStringContainsString('source VARCHAR(32) NOT NULL', $create);
        $connection->executeStatement('ALTER TABLE wiki_import_refs RENAME TO wiki_import_refs_plain');
        $connection->executeStatement(str_replace('source VARCHAR(32) NOT NULL', 'source VARCHAR(32) NOT NULL COLLATE NOCASE', $create));
        $connection->executeStatement('INSERT INTO wiki_import_refs SELECT * FROM wiki_import_refs_plain');
        $connection->executeStatement('DROP TABLE wiki_import_refs_plain');
        $connection->executeStatement("INSERT INTO wiki_import_refs (id, attachment_id, parent_external_id, source_parent_external_id, position, import_hashes, source_updated_at, meta, updated_at, source, kind, external_id, session_key, outcome, space_id, page_id, import_revision_id) SELECT '00000000-0000-4000-8000-0000000000aa', attachment_id, parent_external_id, source_parent_external_id, position, import_hashes, source_updated_at, meta, updated_at, 'CLICKUP', kind, 'doc-look-alike', session_key, outcome, ?, page_id, import_revision_id FROM wiki_import_refs", [$this->other->getId()]);
        self::assertSame(2, (int) $connection->fetchOne("SELECT COUNT(*) FROM wiki_import_refs WHERE source = 'clickup'"));

        $refs   = $this->refs();
        $spaces = [$this->space->getId(), $this->other->getId()];
        self::assertSame(['doc-a'], $this->externalIds($refs->pageRefs($spaces, 'clickup')));
        self::assertEquals([$this->space->getId() => new WikiImportRefSummary(1, 0, 0)], $refs->summary($spaces, 'clickup'));
    }

    /**
     * Audit ZVV-L3 (simulated on SQLite with a case-folding `source`): look-alike mappings read before the exact one
     * never cut a page short: the read goes on past them (keyset after the last row read) to the limit, in at most
     * READ_ROUNDS queries; a page then ends with the cursor of its last record.
     */
    public function testLookAlikeRowsNeverCutAPageShort(): void
    {
        if (WikiTestDatabase::isServer()) {
            self::markTestSkipped('SQLite simulation of a folding collation.');
        }
        $importer = $this->importer();
        $session  = $importer->begin($this->start());
        $importer->upsertPage($session, new WikiImportPage('doc-a', 'A', 'Body'));
        $importer->upsertPage($session, new WikiImportPage('doc-b', 'B', 'Body'));
        $this->foldingSource();
        $this->lookAlikes('doc-a', 0, 5);
        $refs   = $this->refs();
        $spaces = [$this->space->getId()];
        $pageA  = $this->ref('doc-a')->getPage()->getId();

        $start = count($this->sql->sql());
        self::assertSame(['doc-a'], $this->externalIds($refs->pageRefs($spaces, 'clickup', [$pageA], 1)));
        // Rows 1-2, then 3-6 (three look-alikes and the mapping).
        self::assertSame(2, $this->refReads($start));

        // Keyset paging over both pages: one record each, whatever was read past it.
        $seen   = [];
        $cursor = null;
        do {
            $page = $refs->pageRefs($spaces, 'clickup', null, 1, $cursor);
            self::assertLessThanOrEqual(1, count($page));
            $seen   = array_merge($seen, $this->externalIds($page));
            $cursor = $page === [] ? null : WikiImportRefCursor::after($page[0]);
        } while ($page !== []);
        self::assertEqualsCanonicalizing(['doc-a', 'doc-b'], $seen);

        // Bounded: behind 2 + 4 + 8 + 16 = 30 look-alike rows the mapping is not reached.
        $this->lookAlikes('doc-a', 5, 30);
        $start = count($this->sql->sql());
        self::assertSame([], $refs->pageRefs($spaces, 'clickup', [$pageA], 1));
        self::assertSame(WikiImportRefs::READ_ROUNDS, $this->refReads($start));
    }

    /** The mapping table with a case-folding `source` (SQLite NOCASE), the rows kept. */
    private function foldingSource(): void
    {
        $connection = $this->em->getConnection();
        $create     = (string) $connection->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'wiki_import_refs'");
        $connection->executeStatement('ALTER TABLE wiki_import_refs RENAME TO wiki_import_refs_plain');
        $connection->executeStatement(str_replace('source VARCHAR(32) NOT NULL', 'source VARCHAR(32) NOT NULL COLLATE NOCASE', $create));
        $connection->executeStatement('INSERT INTO wiki_import_refs SELECT * FROM wiki_import_refs_plain');
        $connection->executeStatement('DROP TABLE wiki_import_refs_plain');
    }

    /** Copies of a mapping with the source `CLICKUP` and ids below every generated one (read first on its page). */
    private function lookAlikes(string $externalId, int $from, int $to): void
    {
        for ($i = $from; $i < $to; ++$i) {
            $this->em->getConnection()->executeStatement("INSERT INTO wiki_import_refs (id, attachment_id, parent_external_id, source_parent_external_id, position, import_hashes, source_updated_at, meta, updated_at, source, kind, external_id, session_key, outcome, space_id, page_id, import_revision_id) SELECT ?, attachment_id, parent_external_id, source_parent_external_id, position, import_hashes, source_updated_at, meta, updated_at, 'CLICKUP', kind, ?, session_key, outcome, space_id, page_id, import_revision_id FROM wiki_import_refs WHERE external_id = ? AND source = 'clickup'", [sprintf('00000000-0000-4000-8000-%012d', $i), sprintf('look-%02d', $i), $externalId]);
        }
    }

    /** The mapping reads logged since `$start`. */
    private function refReads(int $start): int
    {
        $reads = 0;
        foreach (array_slice($this->sql->sql(), $start) as $line) {
            $reads += str_starts_with($line, 'SELECT') && str_contains($line, 'FROM wiki_import_refs ') ? 1 : 0;
        }

        return $reads;
    }

    private function start(): WikiImportStart
    {
        return new WikiImportStart($this->space->getId(), 'clickup', $this->actor, null, 'ClickUp import');
    }

    private function importer(): WikiImporter
    {
        $dispatcher = new EventDispatcher();

        return new WikiImporter(
            true,
            $this->policy(static fn (): bool => true),
            $this->runner,
            LoadReadinessFactory::pages($this->em, $dispatcher),
            new DoctrineOrmWikiPageRepository($this->em),
            new WikiSlugger(),
            $this->creatorOnly(),
            $dispatcher,
            new WikiImportUrls(),
            'markdown',
            8388608,
            new WikiMarkdownConverter(),
        );
    }

    private function refs(bool $enabled = true, ?WikiImportPolicyInterface $policy = null, bool $trash = true): WikiImportRefs
    {
        return new WikiImportRefs($enabled, $policy ?? $this->policy(static fn (): bool => true), $this->runner, $this->creatorOnly(), $trash);
    }

    private function creatorOnly(): WikiSpaceCreatorOnlyPolicy
    {
        return new WikiSpaceCreatorOnlyPolicy(new DoctrineOrmWikiSpaceRepository($this->em), new WikiCreatorOnlyViewer(new WikiUserClassPolicy(TestUserEntity::class)));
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

    /** A wiki edit: a new current revision. */
    private function edit(WikiPage $page, int $number): WikiPageRevision
    {
        $revision = new WikiPageRevision($page, $number, '<p>edited</p>', $this->ana, 'edited ' . $number);
        $this->em->persist($revision);
        $page->setCurrentRevision($revision);
        $this->em->flush();

        return $revision;
    }

    private function page(string $id): WikiPage
    {
        $page = $this->em->find(WikiPage::class, $id);
        self::assertInstanceOf(WikiPage::class, $page);
        $this->em->refresh($page);

        return $page;
    }

    private function ref(string $externalId): WikiImportRef
    {
        $ref = $this->em->getRepository(WikiImportRef::class)->findOneBy(['externalId' => $externalId, 'kind' => WikiImportRef::KIND_PAGE]);
        self::assertInstanceOf(WikiImportRef::class, $ref);
        $this->em->refresh($ref);

        return $ref;
    }

    /**
     * @return list<string> the external ids of the source's mappings, sorted
     */
    private function externalIdsOf(string $source): array
    {
        /** @var list<string> $ids */
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT external_id FROM wiki_import_refs WHERE source = ? ORDER BY external_id', [$source]);

        return $ids;
    }

    /**
     * @param list<WikiImportRefRecord> $records
     *
     * @return list<string>
     */
    private function externalIds(array $records): array
    {
        return array_map(static fn (WikiImportRefRecord $record): string => $record->externalId, $records);
    }

    private function assertRefused(string $reason, Closure $call): void
    {
        try {
            $call();
            self::fail(sprintf('Expected the refusal %s.', $reason));
        } catch (WikiImportException $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }
}
