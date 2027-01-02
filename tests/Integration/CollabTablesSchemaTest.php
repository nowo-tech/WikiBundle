<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Integration;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadataFactory;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\ToolEvents;
use Nowo\WikiBundle\Doctrine\WikiMetadataListener;
use Nowo\WikiBundle\Entity\WikiComment;
use Nowo\WikiBundle\Entity\WikiCommentReaction;
use Nowo\WikiBundle\Entity\WikiCommentThread;
use Nowo\WikiBundle\Entity\WikiPageFavourite;
use Nowo\WikiBundle\Entity\WikiPageReference;
use Nowo\WikiBundle\Entity\WikiPageVisit;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_map;
use function dirname;
use function method_exists;
use function sys_get_temp_dir;

use const PHP_VERSION_ID;

/**
 * 1.13.1 (Beacon request): without co-editing the generated schema has no collaboration tables, so upgrading hosts get
 * no schema diff until they enable it.
 */
final class CollabTablesSchemaTest extends TestCase
{
    /**
     * @return iterable<string, array{0: bool, 1: bool, 2?: string}>
     */
    public static function modes(): iterable
    {
        yield 'collaboration off' => [false, false];
        yield 'collaboration on' => [true, true];
        // 1.14: the trash table follows the trash switch the same way.
        yield 'trash off' => [false, false, 'trash'];
        yield 'trash on' => [true, true, 'trash'];
    }

    #[DataProvider('modes')]
    public function testTheCollaborationTablesFollowTheSwitch(bool $enabled, bool $expected, string $feature = 'collaboration'): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/Entity', __DIR__ . '/../Stub'], true, sys_get_temp_dir() . '/wiki_sqlite_proxies');
        if (PHP_VERSION_ID >= 80400 && method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }
        $trash    = $feature === 'trash';
        $listener = new WikiMetadataListener('w_spaces', 'w_pages', 'w_page_revisions', TestUserEntity::class, 'w_page_links', 'w_attachments', 'w_page_collab_documents', 'w_page_collab_updates', $trash || $enabled, 'w_page_trash', !$trash || $enabled);
        $events   = new EventManager();
        $events->addEventListener([Events::loadClassMetadata, ToolEvents::postGenerateSchema], $listener);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config, $events);

        $schema = (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
        $tables = array_map(static fn (Table $t): string => $t->getName(), $schema->getTables());

        self::assertContains('w_pages', $tables);
        if ($trash) {
            self::assertSame($expected, $schema->hasTable('w_page_trash'));
            self::assertTrue($schema->hasTable('w_page_collab_documents'));

            return;
        }
        self::assertSame($expected, $schema->hasTable('w_page_collab_documents'));
        self::assertSame($expected, $schema->hasTable('w_page_collab_updates'));
        self::assertTrue($schema->hasTable('w_page_trash'));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function commentModes(): iterable
    {
        yield 'comments off' => [false];
        yield 'comments on' => [true];
    }

    #[DataProvider('commentModes')]
    public function testTheCommentTablesFollowTheSwitch(bool $enabled): void
    {
        // 1.16: <prefix>_comment_threads, _comments and _comment_reactions only with comments.enabled; users remapped.
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/Entity', __DIR__ . '/../Stub'], true, sys_get_temp_dir() . '/wiki_sqlite_proxies');
        if (PHP_VERSION_ID >= 80400 && method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }
        $listener = new WikiMetadataListener('w_spaces', 'w_pages', 'w_page_revisions', TestUserEntity::class, 'w_page_links', 'w_attachments', 'w_page_collab_documents', 'w_page_collab_updates', true, 'w_page_trash', true, 'w_revision_labels', true, 'w', $enabled);
        $events   = new EventManager();
        $events->addEventListener([Events::loadClassMetadata, ToolEvents::postGenerateSchema], $listener);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config, $events);

        $schema = (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
        foreach (['w_comment_threads', 'w_comments', 'w_comment_reactions'] as $table) {
            self::assertSame($enabled, $schema->hasTable($table), $table);
        }
        self::assertTrue($schema->hasTable('w_pages'));
        self::assertSame(TestUserEntity::class, $em->getClassMetadata(WikiComment::class)->getAssociationTargetClass('author'));
        self::assertSame(TestUserEntity::class, $em->getClassMetadata(WikiCommentThread::class)->getAssociationTargetClass('resolvedBy'));
        self::assertSame(TestUserEntity::class, $em->getClassMetadata(WikiCommentReaction::class)->getAssociationTargetClass('user'));
    }

    /**
     * @return iterable<string, array{bool, bool, bool}>
     */
    public static function quickAccessModes(): iterable
    {
        yield 'all off' => [false, false, false];
        yield 'favourites only' => [true, false, false];
        yield 'recents only' => [false, true, false];
        yield 'backlinks only' => [false, false, true];
        yield 'all on' => [true, true, true];
    }

    /** 1.45: `<prefix>_page_favourites`, `_page_visits` and `_page_references` only with their switch, under the prefix. */
    #[DataProvider('quickAccessModes')]
    public function testTheQuickAccessTablesFollowTheirSwitches(bool $favourites, bool $recents, bool $backlinks): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/Entity', __DIR__ . '/../Stub'], true, sys_get_temp_dir() . '/wiki_sqlite_proxies');
        if (PHP_VERSION_ID >= 80400 && method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }
        $listener = new WikiMetadataListener('w_spaces', 'w_pages', 'w_page_revisions', TestUserEntity::class, quickAccessTablePrefix: 'w', favouritesEnabled: $favourites, recentsEnabled: $recents, backlinksEnabled: $backlinks);
        $events   = new EventManager();
        $events->addEventListener([Events::loadClassMetadata, ToolEvents::postGenerateSchema], $listener);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config, $events);

        $schema = (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
        self::assertSame($favourites, $schema->hasTable('w_page_favourites'));
        self::assertSame($recents, $schema->hasTable('w_page_visits'));
        self::assertSame($backlinks, $schema->hasTable('w_page_references'));
        self::assertSame('w_page_favourites', $em->getClassMetadata(WikiPageFavourite::class)->getTableName());
        self::assertSame('w_page_visits', $em->getClassMetadata(WikiPageVisit::class)->getTableName());
        self::assertSame('w_page_references', $em->getClassMetadata(WikiPageReference::class)->getTableName());
    }

    /**
     * 2.15: `<prefix>_import_refs` only with import_api.enabled; audit ZQS-L3: with the option off, a table that already
     * exists stays in the generated schema (a schema diff never drops the mappings), and so does it when the database
     * cannot be asked.
     */
    public function testTheImportTableFollowsItsSwitchButIsNeverDroppedOnceItExists(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/Entity', __DIR__ . '/../Stub'], true, sys_get_temp_dir() . '/wiki_sqlite_proxies');
        if (PHP_VERSION_ID >= 80400 && method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }
        $schemaOf = static function (bool $enabled, ?callable $prepare = null) use ($config): Schema {
            $listener = new WikiMetadataListener('w_spaces', 'w_pages', 'w_page_revisions', TestUserEntity::class, importRefsTableName: 'w_import_refs', importApiEnabled: $enabled);
            $events   = new EventManager();
            $events->addEventListener([Events::loadClassMetadata, ToolEvents::postGenerateSchema], $listener);
            $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config, $events);
            if ($prepare !== null) {
                $prepare($em);
            }

            return (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
        };

        self::assertFalse($schemaOf(false)->hasTable('w_import_refs'));
        self::assertTrue($schemaOf(true)->hasTable('w_import_refs'));
        self::assertTrue($schemaOf(false, static function (EntityManager $em): void {
            $em->getConnection()->executeStatement('CREATE TABLE w_import_refs (id VARCHAR(36) NOT NULL PRIMARY KEY)');
        })->hasTable('w_import_refs'), 'An existing table is kept with the option off.');

        // The database cannot be asked: the table is kept (keeping loses nothing, dropping may).
        $factory = $this->createStub(ClassMetadataFactory::class);
        $factory->method('isTransient')->willReturn(false);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getMetadataFactory')->willReturn($factory);
        $em->method('getConnection')->willThrowException(new RuntimeException('no database'));
        $schema = new Schema();
        $schema->createTable('wiki_import_refs');
        (new WikiMetadataListener('s', 'p', 'r', TestUserEntity::class, collaborationEnabled: true, trashEnabled: true, historyTimeline: true))->postGenerateSchema(new GenerateSchemaEventArgs($em, $schema));
        self::assertTrue($schema->hasTable('wiki_import_refs'));
    }

    /**
     * 2.19: `<prefix>_page_templates` only with templates.enabled; audit ZWC-3: with the option off, a table that already
     * exists stays in the generated schema (a schema diff never drops the templates).
     */
    public function testTheTemplatesTableFollowsItsSwitchButIsNeverDroppedOnceItExists(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/Entity', __DIR__ . '/../Stub'], true, sys_get_temp_dir() . '/wiki_sqlite_proxies');
        if (PHP_VERSION_ID >= 80400 && method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }
        $schemaOf = static function (bool $enabled, ?callable $prepare = null) use ($config): Schema {
            $listener = new WikiMetadataListener('w_spaces', 'w_pages', 'w_page_revisions', TestUserEntity::class, templatesTableName: 'w_page_templates', templatesEnabled: $enabled);
            $events   = new EventManager();
            $events->addEventListener([Events::loadClassMetadata, ToolEvents::postGenerateSchema], $listener);
            $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config, $events);
            if ($prepare !== null) {
                $prepare($em);
            }

            return (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
        };

        self::assertFalse($schemaOf(false)->hasTable('w_page_templates'));
        self::assertTrue($schemaOf(true)->hasTable('w_page_templates'));
        self::assertTrue($schemaOf(false, static function (EntityManager $em): void {
            $em->getConnection()->executeStatement('CREATE TABLE w_page_templates (id VARCHAR(36) NOT NULL PRIMARY KEY)');
        })->hasTable('w_page_templates'), 'An existing table is kept with the option off.');
    }

    public function testOtherEntityManagersAreLeftAlone(): void
    {
        // A host's second entity manager without the wiki entities keeps its own tables, even with the same names.
        $factory = $this->createMock(ClassMetadataFactory::class);
        $factory->method('isTransient')->willReturn(true);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getMetadataFactory')->willReturn($factory);
        $schema = new Schema();
        $schema->createTable('w_page_collab_documents');

        (new WikiMetadataListener('s', 'p', 'r', TestUserEntity::class, 'l', 'a', 'w_page_collab_documents', 'w_page_collab_updates', false))
            ->postGenerateSchema(new GenerateSchemaEventArgs($em, $schema));
        self::assertTrue($schema->hasTable('w_page_collab_documents'));
    }
}
