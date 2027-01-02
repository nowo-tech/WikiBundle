<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Doctrine\ORM\EntityManager;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Template\DoctrineWikiTemplateStore;
use Nowo\WikiBundle\Template\WikiTemplateInput;
use Nowo\WikiBundle\Template\WikiTemplateLimitException;
use Nowo\WikiBundle\Template\WikiTemplatePurposeTakenException;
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
 * 2.19 (WK-TEMPLATES), REQ-RUNTIME-003: the real two-connection races of the template store on MySQL 8.4, MariaDB 11.4
 * and PostgreSQL 16 (skipped on SQLite). Another connection holds a template row, uncommitted; this one reads the
 * space's rows without a lock, inserts, waits on the unique key and, once the other commits, reads again: the cap and
 * the purpose key hold, and no locking read is sent.
 */
final class WikiTemplateStoreRaceTest extends TestCase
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

    public function testTwoRequestsRacingForTheLastSlotLeaveTheCapHeld(): void
    {
        $store = $this->store();
        $store->insert($this->space->getId(), new WikiTemplateInput('First', ''), null, 2);
        $worker = $this->worker(2, '-');

        try {
            $store->insert($this->space->getId(), new WikiTemplateInput('Mine', ''), null, 2);
            self::fail('The other request took the last slot.');
        } catch (WikiTemplateLimitException $exception) {
            self::assertSame(2, $exception->limit);
        }

        self::assertSame('committed', $this->finish($worker));
        self::assertSame(2, $this->rowCount());
        $this->assertNoLockingRead();
    }

    public function testALostSlotIsTakenAtTheNextFreeOne(): void
    {
        $store  = $this->store();
        $worker = $this->worker(1, '-');

        $row = $store->insert($this->space->getId(), new WikiTemplateInput('Mine', ''), null, 5);

        self::assertSame('committed', $this->finish($worker));
        self::assertSame(2, $row->slot);
        self::assertSame(2, $this->rowCount());
        $this->assertNoLockingRead();
    }

    public function testTwoRequestsRacingForAPurposeGiveOneTemplate(): void
    {
        $store  = $this->store();
        $worker = $this->worker(7, 'postmortem');

        try {
            $store->insert($this->space->getId(), new WikiTemplateInput('Mine', '', null, 'postmortem'), null, 50);
            self::fail('The other request took the purpose.');
        } catch (WikiTemplatePurposeTakenException) {
        }

        self::assertSame('committed', $this->finish($worker));
        self::assertSame(1, $this->rowCount());
        $this->assertNoLockingRead();
    }

    private function store(): DoctrineWikiTemplateStore
    {
        return new DoctrineWikiTemplateStore(new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0));
    }

    /**
     * Starts the worker (it writes a template of the space at `$slot`, uncommitted) and waits until it is written.
     *
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function worker(int $slot, string $purpose): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/Race/template-worker.php', $this->space->getId(), (string) $slot, $purpose, '1.5'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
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

    private function assertNoLockingRead(): void
    {
        foreach ($this->sql->sql() as $line) {
            self::assertFalse(str_contains($line, 'FOR UPDATE') || str_contains($line, 'FOR SHARE') || str_contains($line, 'LOCK IN SHARE MODE'), $line);
        }
    }

    private function rowCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_page_templates');
    }
}
