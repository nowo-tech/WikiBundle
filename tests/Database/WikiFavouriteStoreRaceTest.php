<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Doctrine\ORM\EntityManager;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\QuickAccess\DoctrineWikiFavouriteStore;
use Nowo\WikiBundle\QuickAccess\FavouriteAddResult;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use PHPUnit\Framework\TestCase;

use function fclose;
use function fgets;
use function is_resource;
use function proc_close;
use function proc_open;
use function str_contains;
use function str_starts_with;
use function stream_get_contents;
use function trim;

use const PHP_BINARY;

/**
 * 2.18 (#601), REQ-RUNTIME-003: the real two-connection race for the last favourite slot on MySQL 8.4 / 9.7, MariaDB
 * 11.4 and PostgreSQL 16 (skipped on SQLite). Another connection holds the last free slot of the person, uncommitted
 * (the other request's insert); this one reads the person's rows without a lock, picks the same slot, waits on the
 * unique key and, once the other commits, reads again: exactly one of the two is Added, the limit holds, no locking
 * read is sent. The same with the same page: AlreadyFavourite.
 */
final class WikiFavouriteStoreRaceTest extends TestCase
{
    private EntityManager $em;

    private RecordingLogger $sql;

    private WikiSpace $space;

    protected function setUp(): void
    {
        if (!WikiTestDatabase::isServer()) {
            self::markTestSkipped('Needs MySQL, MariaDB or PostgreSQL in ' . WikiTestDatabase::ENV . '.');
        }
        $this->sql   = new RecordingLogger();
        $this->em    = WikiTestDatabase::create($this->sql);
        $this->space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 'team-1');
        $this->em->persist($this->space);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->em)) {
            $this->em->getConnection()->close();
        }
    }

    public function testTwoConnectionsRacingForTheLastSlotGiveExactlyOneAdded(): void
    {
        $store = $this->store();
        self::assertSame(FavouriteAddResult::Added, $store->add('u-1', $this->page('a'), 2));
        $worker = $this->worker($this->page('b'), 2);

        $result = $store->add('u-1', $this->page('c'), 2);

        self::assertSame('committed', $this->finish($worker));
        self::assertSame(FavouriteAddResult::LimitReached, $result);
        self::assertSame(2, $this->rowCount());
        self::assertSame(2, $store->countOf('u-1'));
        foreach ($this->sql->sql() as $line) {
            self::assertFalse(str_contains($line, 'FOR UPDATE'), $line);
        }
    }

    public function testTheSamePageAddedByTheOtherConnectionIsAlreadyAFavourite(): void
    {
        $store  = $this->store();
        $page   = $this->page('a');
        $worker = $this->worker($page, 1);

        $result = $store->add('u-1', $page, 5);

        self::assertSame('committed', $this->finish($worker));
        self::assertSame(FavouriteAddResult::AlreadyFavourite, $result);
        self::assertSame(1, $this->rowCount());
    }

    private function store(): DoctrineWikiFavouriteStore
    {
        return new DoctrineWikiFavouriteStore(new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0));
    }

    private function page(string $slug): string
    {
        $page = new WikiPage($this->space, $slug, $slug);
        $this->em->persist($page);
        $this->em->flush();

        return $page->getId();
    }

    /**
     * Starts the worker (it writes u-1's favourite of `$pageId` with `$slot`, uncommitted) and waits until it is written.
     *
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function worker(string $pageId, int $slot): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/Race/favourite-worker.php', 'wiki_page_favourites', $pageId, 'u-1', '1.5', (string) $slot], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertTrue(is_resource($process));
        if (trim((string) fgets($pipes[1])) !== 'ready') {
            self::fail('The worker did not start: ' . stream_get_contents($pipes[2]));
        }
        // This session waits up to 5 s for the worker's commit (it holds its row 1.5 s).
        $this->em->getConnection()->executeStatement(str_starts_with((string) WikiTestDatabase::url(), 'mysql')
            ? 'SET SESSION innodb_lock_wait_timeout = 5'
            : "SET lock_timeout = '5s'");

        return [$process, $pipes];
    }

    /**
     * @param array{0: resource, 1: array<int, resource>} $worker
     */
    private function finish(array $worker): string
    {
        [$process, $pipes] = $worker;
        $line              = trim((string) fgets($pipes[1]));
        $errors            = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        self::assertSame('', $errors);

        return $line;
    }

    private function rowCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_page_favourites');
    }
}
