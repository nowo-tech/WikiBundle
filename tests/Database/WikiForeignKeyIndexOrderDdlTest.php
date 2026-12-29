<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\WikiBundle\Tests\Support\ForeignKeyOrphanProbe;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function str_contains;
use function version_compare;

/**
 * 2.16: the `wiki_comment_threads` index statements of docs/UPGRADING.md ("To 2.16.0") turn a 2.15 table into exactly
 * what the 2.16 mapping creates (no schema diff afterwards), and the page foreign key refuses a missing page again. The
 * 2.15 layout is rebuilt first (the composite index led by `page_id`, then the single-column one), and the orphan check
 * query of the guide finds the thread such a table accepted on MySQL 9.7. Every statement is in the guide verbatim.
 */
final class WikiForeignKeyIndexOrderDdlTest extends TestCase
{
    /** 2.15's indexes of the table, in its key order (rebuilds an old install from a fresh 2.16 schema). */
    public const LAYOUT_215 = [
        'mysql' => ['ALTER TABLE wiki_comment_threads DROP INDEX wiki_comment_thread_resolved_page, DROP INDEX IDX_914EFA5EC4663E4, ADD INDEX wiki_comment_thread_page (page_id, resolved_at), ADD INDEX IDX_914EFA5EC4663E4 (page_id)'],
        'other' => ['DROP INDEX wiki_comment_thread_resolved_page', 'CREATE INDEX wiki_comment_thread_page ON wiki_comment_threads (page_id, resolved_at)'],
    ];

    /** The documented upgrade (docs/UPGRADING.md, "To 2.16.0"). */
    public const UPGRADE = [
        'mysql' => ['ALTER TABLE wiki_comment_threads DROP INDEX wiki_comment_thread_page, ADD INDEX wiki_comment_thread_resolved_page (resolved_at, page_id)'],
        'other' => ['DROP INDEX wiki_comment_thread_page', 'CREATE INDEX wiki_comment_thread_resolved_page ON wiki_comment_threads (resolved_at, page_id)', 'CREATE INDEX IF NOT EXISTS IDX_914EFA5EC4663E4 ON wiki_comment_threads (page_id)'],
    ];

    /** The documented upgrade when the table has no single-column `page_id` index (hosts that dropped it). */
    public const UPGRADE_WITHOUT_PAGE_INDEX = 'ALTER TABLE wiki_comment_threads ADD INDEX IDX_914EFA5EC4663E4 (page_id), DROP INDEX wiki_comment_thread_page, ADD INDEX wiki_comment_thread_resolved_page (resolved_at, page_id)';

    public const ORPHANS = 'SELECT t.id, t.page_id FROM wiki_comment_threads t LEFT JOIN wiki_pages p ON p.id = t.page_id WHERE p.id IS NULL';

    public function testTheDocumentedStatementsFixA215Table(): void
    {
        $em         = WikiTestDatabase::create();
        $connection = $em->getConnection();
        $fresh      = $this->diff($em);
        $this->execute($connection, self::LAYOUT_215[$this->platform($connection)]);
        $nineSeven = $this->isMySql97($connection);

        $probe = new ForeignKeyOrphanProbe($connection);
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::assertSame(['wiki_comment_threads(page_id) -> wiki_pages: first index wiki_comment_thread_page (page_id, resolved_at), resolved_at nullable'], $probe->compositeFirstIndexes());
        }
        self::assertSame($nineSeven ? ['wiki_comment_threads(page_id) -> wiki_pages'] : [], (new ForeignKeyOrphanProbe($connection))->orphansAccepted());
        $this->assertOrphanQueryFindsAThreadOfNoPage($connection);

        $this->execute($connection, self::UPGRADE[$this->platform($connection)]);
        self::assertSame($fresh, $this->diff($em), 'the same schema as a fresh 2.16 install');
        self::assertSame([], $this->diff($em));
        self::assertSame([], (new ForeignKeyOrphanProbe($connection))->compositeFirstIndexes());
        self::assertSame([], (new ForeignKeyOrphanProbe($connection))->orphansAccepted());
        $connection->close();
    }

    public function testTheVariantWithoutTheSingleColumnIndexFixesTheTableOnMySql(): void
    {
        $em         = WikiTestDatabase::create();
        $connection = $em->getConnection();
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $connection->close();
            self::markTestSkipped('MySQL / MariaDB statement (WIKI_TEST_DATABASE_URL).');
        }
        $connection->executeStatement('ALTER TABLE wiki_comment_threads DROP INDEX wiki_comment_thread_resolved_page, ADD INDEX wiki_comment_thread_page (page_id, resolved_at), DROP INDEX IDX_914EFA5EC4663E4');

        $connection->executeStatement(self::UPGRADE_WITHOUT_PAGE_INDEX);
        self::assertSame([], $this->diff($em));
        self::assertSame([], (new ForeignKeyOrphanProbe($connection))->compositeFirstIndexes());
        self::assertSame([], (new ForeignKeyOrphanProbe($connection))->orphansAccepted());
        $connection->close();
    }

    public function testEveryStatementIsInTheUpgradeGuide(): void
    {
        $guide = (string) file_get_contents(__DIR__ . '/../../docs/UPGRADING.md');
        foreach ([...self::UPGRADE['mysql'], ...self::UPGRADE['other'], self::UPGRADE_WITHOUT_PAGE_INDEX, self::ORPHANS] as $sql) {
            self::assertTrue(str_contains($guide, $sql . ';'), $sql);
        }
    }

    /** The orphan check query of the guide finds a thread of no page (written with the checks off, as 9.7 let through). */
    private function assertOrphanQueryFindsAThreadOfNoPage(Connection $connection): void
    {
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        if (!$mysql && !$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return; // PostgreSQL cannot write it without superuser settings
        }
        $connection->executeStatement($mysql ? 'SET FOREIGN_KEY_CHECKS = 0' : 'PRAGMA foreign_keys = OFF');
        $connection->executeStatement("INSERT INTO wiki_comment_threads (id, page_id, created_at, updated_at) VALUES ('t-orphan', 'no-such-page', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $connection->executeStatement($mysql ? 'SET FOREIGN_KEY_CHECKS = 1' : 'PRAGMA foreign_keys = ON');
        self::assertSame([['id' => 't-orphan', 'page_id' => 'no-such-page']], $connection->fetchAllAssociative(self::ORPHANS));
        $connection->executeStatement("DELETE FROM wiki_comment_threads WHERE id = 't-orphan'");
    }

    /** @param list<string> $statements */
    private function execute(Connection $connection, array $statements): void
    {
        foreach ($statements as $sql) {
            $connection->executeStatement($sql);
        }
    }

    /** @return list<string> */
    private function diff(EntityManager $em): array
    {
        return (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata());
    }

    private function platform(Connection $connection): string
    {
        return $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? 'mysql' : 'other';
    }

    /** MySQL 9.7 or later (not MariaDB): foreign keys checked in the SQL layer. */
    private function isMySql97(Connection $connection): bool
    {
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return false;
        }
        $version = (string) $connection->fetchOne('SELECT VERSION()');

        return !str_contains($version, 'MariaDB') && version_compare($version, '9.7', '>=');
    }
}
