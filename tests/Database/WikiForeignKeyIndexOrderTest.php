<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Doctrine\ORM\Tools\SchemaTool;
use Nowo\WikiBundle\Doctrine\WikiMetadataListener;
use Nowo\WikiBundle\Tests\Support\ForeignKeyOrphanProbe;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function count;
use function implode;

/**
 * 2.16: every foreign key of a fresh schema refuses a row that points at a missing parent while the row's nullable
 * columns are NULL. MySQL 9.7 (`innodb_native_foreign_keys=OFF`) skipped that check when the first index led by the
 * foreign key column was composite and the row had NULL in a later column of it: `wiki_comment_threads.page_id`, first
 * index `wiki_comment_thread_page (page_id, resolved_at)`, accepted a thread of no page. Runs on SQLite (with
 * `foreign_keys` on), MySQL 8.4 and 9.7, MariaDB and PostgreSQL (`WIKI_TEST_DATABASE_URL`); on MySQL and MariaDB the
 * server's own key order is checked as well, and the schema diff of the fixed mapping stays empty.
 */
final class WikiForeignKeyIndexOrderTest extends TestCase
{
    /** @return iterable<string, array{bool, bool, string, bool}> */
    public static function schemas(): iterable
    {
        yield 'default schema' => [false, false, WikiMetadataListener::USER_REFERENCE_ENTITY, false];
        yield 'published and creator-only spaces' => [true, true, WikiMetadataListener::USER_REFERENCE_ENTITY, false];
        yield 'user_reference id' => [true, true, WikiMetadataListener::USER_REFERENCE_ID, false];
        yield 'XML mapping' => [true, true, WikiMetadataListener::USER_REFERENCE_ENTITY, true];
        yield 'XML mapping, user_reference id' => [false, false, WikiMetadataListener::USER_REFERENCE_ID, true];
    }

    #[DataProvider('schemas')]
    public function testEveryForeignKeyRefusesAMissingParent(bool $publishedSpaces, bool $creatorOnly, string $userReference, bool $xmlMapping): void
    {
        $em    = WikiTestDatabase::create(userReference: $userReference, publishedSpaces: $publishedSpaces, creatorOnly: $creatorOnly, xmlMapping: $xmlMapping);
        $probe = new ForeignKeyOrphanProbe($em->getConnection());

        // With user_reference: id the user fields are plain string columns, so the keys to the user table are gone.
        $minimum = $userReference === WikiMetadataListener::USER_REFERENCE_ID ? 18 : 20;
        self::assertGreaterThanOrEqual($minimum, count($probe->foreignKeys()), implode("\n", $probe->foreignKeys()));
        self::assertSame([], $probe->compositeFirstIndexes());
        self::assertSame([], $probe->orphansAccepted());

        // The fixed mapping is what the created schema has: no diff on any platform.
        self::assertSame([], (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()));
        $em->getConnection()->close();
    }
}
