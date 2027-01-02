<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Doctrine\ORM\EntityManager;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageFavourite;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\QuickAccess\DoctrineWikiFavouriteStore;
use Nowo\WikiBundle\QuickAccess\FavouriteAddResult;
use Nowo\WikiBundle\QuickAccess\WikiFavouriteResult;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccessStore;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_slice;
use function count;
use function sprintf;
use function str_contains;

/**
 * 2.18 (#601): the kit's favourite store ({@see DoctrineWikiFavouriteStore}) on SQLite and — through
 * WIKI_TEST_DATABASE_URL — MySQL, MariaDB and PostgreSQL: added / already a favourite / limit reached, the lowest free
 * slot, a slot freed by a removal and by the page's deletion (cascade), rows written before 2.18 (NULL slot), removal
 * by page id and by the 2.17 row id (never another person's row), exact ids, the bounded retries and no locking read
 * in the SQL. The two-connection race for the last slot is {@see WikiFavouriteStoreRaceTest}.
 */
final class WikiFavouriteStoreTest extends TestCase
{
    private EntityManager $em;

    private RecordingLogger $sql;

    private DoctrineWikiFavouriteStore $store;

    private WikiSpace $space;

    protected function setUp(): void
    {
        $this->sql   = new RecordingLogger();
        $this->em    = WikiTestDatabase::create($this->sql);
        $this->store = new DoctrineWikiFavouriteStore(new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0));
        $this->space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 'team-1');
        $this->em->persist($this->space);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->close();
    }

    public function testAddedAlreadyAFavouriteAndLimitReached(): void
    {
        [$a, $b, $c] = [$this->page('a'), $this->page('b'), $this->page('c')];
        $start       = count($this->sql->sql());

        self::assertSame(FavouriteAddResult::Added, $this->store->add('u-1', $a, 2));
        self::assertSame(FavouriteAddResult::AlreadyFavourite, $this->store->add('u-1', $a, 2));
        self::assertSame(FavouriteAddResult::Added, $this->store->add('u-1', $b, 2));
        self::assertSame(FavouriteAddResult::LimitReached, $this->store->add('u-1', $c, 2));
        // Already a favourite wins over a full list; a larger limit (hidden favourites) lets one more in.
        self::assertSame(FavouriteAddResult::AlreadyFavourite, $this->store->add('u-1', $b, 1));
        self::assertSame(FavouriteAddResult::Added, $this->store->add('u-1', $c, 3));
        self::assertSame(FavouriteAddResult::LimitReached, $this->store->add('u-2', $c, 0));
        self::assertSame([1, 2, 3], $this->slots('u-1'));
        self::assertSame(3, $this->store->countOf('u-1'));
        self::assertSame(0, $this->store->countOf('u-2'));

        // The newest first, at most the limit.
        $this->age('u-1', [$a => '2026-12-01 10:00:00', $b => '2026-12-03 10:00:00', $c => '2026-12-02 10:00:00']);
        self::assertSame([$b, $c, $a], $this->store->pageIdsOf('u-1', 10));
        self::assertSame([$b], $this->store->pageIdsOf('u-1', 1));
        self::assertSame([], $this->store->pageIdsOf('u-1', 0));
        self::assertSame([], $this->store->pageIdsOf('', 10));

        // A removal frees its slot: the next favourite takes the lowest free one.
        self::assertTrue($this->store->remove('u-1', $b));
        self::assertFalse($this->store->remove('u-1', $b));
        $d = $this->page('d');
        self::assertSame(FavouriteAddResult::Added, $this->store->add('u-1', $d, 3));
        self::assertSame([1, 2, 3], $this->slots('u-1'));
        self::assertSame(2, $this->slotOf('u-1', $d));

        // A limit beyond SMALLINT is bounded.
        self::assertSame(FavouriteAddResult::Added, $this->store->add('u-3', $a, 1_000_000));

        // No locking read anywhere (house rule for MySQL / MariaDB).
        $lines = array_slice($this->sql->sql(), $start);
        self::assertNotSame([], $lines);
        foreach ($lines as $line) {
            self::assertFalse(str_contains($line, 'FOR UPDATE'), $line);
        }
    }

    public function testRowsWrittenBefore218CountButHoldNoSlot(): void
    {
        [$a, $b, $c, $d] = [$this->page('a'), $this->page('b'), $this->page('c'), $this->page('d')];
        // 2.17 rows: no slot (the deprecated writer of WikiQuickAccessStore writes them the same way).
        $legacy = new WikiQuickAccessStore(new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0));
        self::assertSame(WikiFavouriteResult::Added, $legacy->addFavourite($this->entity($a), 'u-1'));
        self::assertSame(WikiFavouriteResult::Added, $legacy->addFavourite($this->entity($b), 'u-1'));
        self::assertSame([null, null], $this->slots('u-1'));

        self::assertSame(FavouriteAddResult::AlreadyFavourite, $this->store->add('u-1', $a, 3));
        self::assertSame(FavouriteAddResult::Added, $this->store->add('u-1', $c, 3));
        self::assertSame(FavouriteAddResult::LimitReached, $this->store->add('u-1', $d, 3));
        self::assertSame(3, $this->store->countOf('u-1'));
        self::assertSame([1, null, null], $this->slots('u-1'));

        $slots = array_map(static fn (WikiPageFavourite $row): ?int => $row->getSlot(), $this->em->getRepository(WikiPageFavourite::class)->findBy(['userId' => 'u-1'], ['slot' => 'ASC']));
        self::assertContains(1, $slots);
        self::assertContains(null, $slots);

        // The deprecated row-id removal of the 2.17 store: only the person's own row, exactly.
        $e = $this->page('e');
        $legacy->addFavourite($this->entity($e), 'u-1');
        self::assertFalse($legacy->removeFavouriteById($this->rowId('u-1', $e), 'u-2'));
        self::assertTrue($legacy->removeFavouriteById($this->rowId('u-1', $e), 'u-1'));

        // Removed by page id like any other; by its 2.17 row id (one minor).
        self::assertTrue($this->store->remove('u-1', $a));
        self::assertTrue($this->store->removeByRowId('u-1', $this->rowId('u-1', $b)));
        self::assertSame([$c], $this->store->pageIdsOf('u-1', 10));
    }

    public function testNeverAnotherPersonsRow(): void
    {
        $a = $this->page('a');
        $this->store->add('u-1', $a, 5);
        $this->store->add('u-2', $a, 5);
        $other = $this->rowId('u-2', $a);

        self::assertFalse($this->store->removeByRowId('u-1', $other));
        self::assertFalse($this->store->removeByRowId('u-1', '00000000-0000-4000-8000-000000000000'));
        self::assertTrue($this->store->remove('u-1', $a));
        self::assertFalse($this->store->remove('u-1', $a));
        self::assertSame([$a], $this->store->pageIdsOf('u-2', 10));
        self::assertTrue($this->store->removeByRowId('u-2', $other));
        self::assertSame([], $this->store->pageIdsOf('u-2', 10));

        // Exact ids: Alice is not alice.
        $this->store->add('alice', $a, 5);
        self::assertSame([], $this->store->pageIdsOf('Alice', 10));
        self::assertSame(0, $this->store->countOf('Alice'));
        self::assertSame(FavouriteAddResult::Added, $this->store->add('Alice', $a, 5));
        self::assertTrue($this->store->remove('Alice', $a));
        self::assertSame([$a], $this->store->pageIdsOf('alice', 10));
    }

    /** The page's deletion frees the slot (the row goes with it: ON DELETE CASCADE). */
    public function testDeletingThePageFreesTheSlot(): void
    {
        if (!WikiTestDatabase::isServer()) {
            self::markTestSkipped('SQLite does not enforce the foreign keys of this test database.');
        }
        [$a, $b, $c] = [$this->page('a'), $this->page('b'), $this->page('c')];
        $this->store->add('u-1', $a, 2);
        $this->store->add('u-1', $b, 2);
        self::assertSame(FavouriteAddResult::LimitReached, $this->store->add('u-1', $c, 2));

        $this->em->getConnection()->executeStatement('DELETE FROM wiki_pages WHERE id = ?', [$a]);

        self::assertSame(FavouriteAddResult::Added, $this->store->add('u-1', $c, 2));
        self::assertSame(1, $this->slotOf('u-1', $c));
    }

    /**
     * Audit VC-2 (simulated on SQLite with a case-folding column, as a PAD SPACE or folding collation on a server): a
     * look-alike person's rows never count and their slots are avoided, so the insert never collides with them.
     */
    /**
     * A folding collation (simulated on SQLite with NOCASE, both real unique keys kept): a look-alike person's slots are
     * avoided, and (audit ZVV-L2) a look-alike row of the same page answers AlreadyFavourite (2.17: Unchanged) with no
     * insert, never a lock conflict (a row a concurrent request writes between the read and the insert makes the insert
     * fail and the read again answers the same).
     */
    public function testALookAlikePersonsSlotsAreAvoided(): void
    {
        if (WikiTestDatabase::isServer()) {
            self::markTestSkipped('SQLite simulation of a folding collation.');
        }
        $this->foldingTable();
        [$a, $b] = [$this->page('a'), $this->page('b')];

        self::assertSame(FavouriteAddResult::Added, $this->store->add('alice', $a, 1));
        $start = count($this->sql->sql());
        self::assertSame(FavouriteAddResult::AlreadyFavourite, $this->store->add('Alice', $a, 1));
        self::assertSame(0, $this->inserts($start));
        self::assertSame(WikiFavouriteResult::Unchanged, FavouriteAddResult::AlreadyFavourite->toResult());
        self::assertSame(FavouriteAddResult::Added, $this->store->add('Alice', $b, 1));
        self::assertSame(1, $this->store->countOf('Alice'));
        self::assertSame(1, $this->store->countOf('alice'));
        self::assertSame([$a], $this->store->pageIdsOf('alice', 10));
        self::assertSame([$b], $this->store->pageIdsOf('Alice', 10));
        self::assertFalse($this->store->remove('Alice', $a));
        self::assertTrue($this->store->remove('Alice', $b));
        self::assertSame([$a], $this->store->pageIdsOf('alice', 10));

        self::assertTrue($this->em->isOpen());
    }

    /**
     * Audit ZVV-L3: look-alike rows newer than the person's own (folding collation) never cut the list short: the read
     * goes on past them to the limit, in at most READ_ROUNDS queries.
     */
    public function testTheListFillsItsLimitPastLookAlikeRows(): void
    {
        if (WikiTestDatabase::isServer()) {
            self::markTestSkipped('SQLite simulation of a folding collation.');
        }
        $this->foldingTable();
        $connection = $this->em->getConnection();
        $own        = [];
        foreach (['2026-01-01 10:00:00', '2026-01-02 10:00:00'] as $i => $at) {
            $own[] = $page = $this->page('own-' . $i);
            $connection->insert('wiki_page_favourites', ['id' => 'own-' . $i, 'page_id' => $page, 'user_id' => 'alice', 'slot' => $i + 1, 'created_at' => $at]);
        }
        for ($i = 0; $i < 9; ++$i) {
            $connection->insert('wiki_page_favourites', ['id' => sprintf('look-%02d', $i), 'page_id' => $this->page('look-' . $i), 'user_id' => 'ALICE', 'slot' => 100 + $i, 'created_at' => sprintf('2026-02-%02d 10:00:00', $i + 1)]);
        }

        // Limit 1: rows 1-2 (look-alikes), 3-6 (look-alikes), 7-14 (three look-alikes, then the person's newest).
        $start = count($this->sql->sql());
        self::assertSame([$own[1]], $this->store->pageIdsOf('alice', 1));
        self::assertSame(3, $this->selects($start));
        $start = count($this->sql->sql());
        self::assertSame([$own[1], $own[0]], $this->store->pageIdsOf('alice', 2));
        self::assertSame(2, $this->selects($start));
        // The rows run out: what there is, after one short query.
        $start = count($this->sql->sql());
        self::assertSame([$own[1], $own[0]], $this->store->pageIdsOf('alice', 6));
        self::assertSame(1, $this->selects($start));

        // Bounded: behind 2 + 4 + 8 + 16 = 30 look-alike rows the person's row is not reached.
        for ($i = 9; $i < 30; ++$i) {
            $connection->insert('wiki_page_favourites', ['id' => sprintf('look-%02d', $i), 'page_id' => $this->page('look-' . $i), 'user_id' => 'ALICE', 'slot' => 100 + $i, 'created_at' => sprintf('2026-03-%02d 10:00:00', $i - 8)]);
        }
        $start = count($this->sql->sql());
        self::assertSame([], $this->store->pageIdsOf('alice', 1));
        self::assertSame(DoctrineWikiFavouriteStore::READ_ROUNDS, $this->selects($start));
    }

    /** A unique violation on every insert (simulated on SQLite): at most MAX_ATTEMPTS inserts, then a lock conflict. */
    public function testTheRetriesAreBounded(): void
    {
        if (WikiTestDatabase::isServer()) {
            self::markTestSkipped('SQLite simulation; the servers run the real race in WikiFavouriteStoreRaceTest.');
        }
        $a = $this->page('a');
        $this->em->getConnection()->executeStatement("CREATE TRIGGER wk_fav_slot_race BEFORE INSERT ON wiki_page_favourites BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: wiki_page_favourites.user_id, wiki_page_favourites.slot'); END");
        $start = count($this->sql->sql());

        try {
            $this->store->add('u-1', $a, 5);
            self::fail('Expected the lock conflict.');
        } catch (TransientStorageFailure $failure) {
            self::assertSame(1, $failure->retryAfterSeconds());
        }
        $inserts = 0;
        foreach (array_slice($this->sql->sql(), $start) as $line) {
            $inserts += str_contains($line, 'INSERT INTO wiki_page_favourites') ? 1 : 0;
        }
        self::assertSame(DoctrineWikiFavouriteStore::MAX_ATTEMPTS, $inserts);
        self::assertTrue($this->em->isOpen());
    }

    /** The favourites table with a case-folding `user_id` (SQLite NOCASE) and both real unique keys. */
    private function foldingTable(): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement('DROP TABLE wiki_page_favourites');
        $connection->executeStatement('CREATE TABLE wiki_page_favourites (id VARCHAR(36) NOT NULL PRIMARY KEY, page_id VARCHAR(36) NOT NULL, user_id VARCHAR(128) NOT NULL COLLATE NOCASE, slot SMALLINT DEFAULT NULL, created_at DATETIME NOT NULL)');
        $connection->executeStatement('CREATE UNIQUE INDEX wiki_page_favourite_unique ON wiki_page_favourites (user_id, page_id)');
        $connection->executeStatement('CREATE UNIQUE INDEX wiki_page_favourite_slot ON wiki_page_favourites (user_id, slot)');
    }

    /** The favourite inserts logged since `$start`. */
    private function inserts(int $start): int
    {
        $inserts = 0;
        foreach (array_slice($this->sql->sql(), $start) as $line) {
            $inserts += str_contains($line, 'INSERT INTO wiki_page_favourites') ? 1 : 0;
        }

        return $inserts;
    }

    /** The favourite reads logged since `$start`. */
    private function selects(int $start): int
    {
        $selects = 0;
        foreach (array_slice($this->sql->sql(), $start) as $line) {
            $selects += str_contains($line, 'SELECT') && str_contains($line, 'FROM wiki_page_favourites') ? 1 : 0;
        }

        return $selects;
    }

    private function page(string $slug): string
    {
        $page = new WikiPage($this->space, $slug, $slug);
        $this->em->persist($page);
        $this->em->flush();

        return $page->getId();
    }

    private function entity(string $id): WikiPage
    {
        $page = $this->em->find(WikiPage::class, $id);
        self::assertInstanceOf(WikiPage::class, $page);

        return $page;
    }

    /**
     * @return list<int|null> the person's slots, by slot (NULL last)
     */
    private function slots(string $userId): array
    {
        $slots = [];
        foreach ($this->em->getConnection()->fetchFirstColumn('SELECT slot FROM wiki_page_favourites WHERE user_id = ? ORDER BY CASE WHEN slot IS NULL THEN 1 ELSE 0 END, slot', [$userId]) as $slot) {
            $slots[] = $slot === null ? null : (int) $slot;
        }

        return $slots;
    }

    private function slotOf(string $userId, string $pageId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT slot FROM wiki_page_favourites WHERE user_id = ? AND page_id = ?', [$userId, $pageId]);
    }

    private function rowId(string $userId, string $pageId): string
    {
        return (string) $this->em->getConnection()->fetchOne('SELECT id FROM wiki_page_favourites WHERE user_id = ? AND page_id = ?', [$userId, $pageId]);
    }

    /**
     * @param array<string, string> $times page id => created_at
     */
    private function age(string $userId, array $times): void
    {
        foreach ($times as $pageId => $time) {
            $this->em->getConnection()->executeStatement(sprintf('UPDATE %s SET created_at = ? WHERE user_id = ? AND page_id = ?', $this->em->getClassMetadata(WikiPageFavourite::class)->getTableName()), [$time, $userId, $pageId]);
        }
    }
}
