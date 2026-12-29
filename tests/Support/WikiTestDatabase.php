<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Support;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Mapping\Driver\SimplifiedXmlDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\ToolEvents;
use Doctrine\Persistence\Mapping\Driver\MappingDriverChain;
use Nowo\WikiBundle\DependencyInjection\WikiDoctrineMapping;
use Nowo\WikiBundle\Doctrine\Type\WikiUserRefType;
use Nowo\WikiBundle\Doctrine\WikiMetadataListener;
use Nowo\WikiBundle\Doctrine\WikiSpaceCollationListener;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Psr\Log\LoggerInterface;

use function dirname;
use function getenv;
use function getmypid;
use function is_string;
use function method_exists;
use function sys_get_temp_dir;

use const PHP_VERSION_ID;

/**
 * Spec 218: the database of the `database` test suite. `WIKI_TEST_DATABASE_URL` names a MySQL or PostgreSQL database
 * (CI runs both); without it, SQLite in memory. The schema is dropped and created again for each entity manager built
 * by {@see self::create()}, so the database must be a throwaway one.
 */
final class WikiTestDatabase
{
    public const ENV = 'WIKI_TEST_DATABASE_URL';

    /** The URL of the external database, or null for SQLite in memory. */
    public static function url(): ?string
    {
        $url = getenv(self::ENV);

        return is_string($url) && $url !== '' ? $url : null;
    }

    /** Whether the tests run against a server (MySQL / PostgreSQL), where a second connection sees the first one's commits. */
    public static function isServer(): bool
    {
        return self::url() !== null;
    }

    /** A fresh schema and an entity manager on it; `$xmlMapping` (2.16) reads the bundle's XML mapping instead of the attributes. */
    public static function create(?LoggerInterface $sqlLogger = null, string $userReference = WikiMetadataListener::USER_REFERENCE_ENTITY, bool $publishedSpaces = false, bool $creatorOnly = false, bool $xmlMapping = false): EntityManager
    {
        $em = self::connect($sqlLogger, $userReference, null, $publishedSpaces, $creatorOnly, $xmlMapping);
        // 1.31.1 (house rule LQ): the binary NO PAD collation of `owner_scope_id` on MySQL / MariaDB, as in a host.
        $em->getEventManager()->addEventListener(ToolEvents::postGenerateSchema, new WikiSpaceCollationListener($em));
        $tool = new SchemaTool($em);
        $all  = $em->getMetadataFactory()->getAllMetadata();
        if (self::isServer()) {
            $tool->dropDatabase();
        }
        $tool->createSchema($all);

        return $em;
    }

    /**
     * Another entity manager (and connection) on the same database, schema untouched: for concurrency tests. `$url`
     * (1.49.1) names another database instead; with a `serverVersion` it gives the platform of a server that is never
     * connected to, for schema generation tests.
     */
    public static function connect(?LoggerInterface $sqlLogger = null, string $userReference = WikiMetadataListener::USER_REFERENCE_ENTITY, ?string $url = null, bool $publishedSpaces = false, bool $creatorOnly = false, bool $xmlMapping = false): EntityManager
    {
        // 1.36 (database.user_reference: id): the column type of the stored user ids, as the bundle's prepend registers it.
        if (!Type::hasType(WikiUserRefType::NAME)) {
            Type::addType(WikiUserRefType::NAME, WikiUserRefType::class);
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(
            [dirname(__DIR__, 2) . '/src/Entity', __DIR__ . '/../Stub'],
            true,
            // One directory per process: concurrent workers would race to write the same proxy file.
            sys_get_temp_dir() . '/wiki_db_proxies_' . getmypid(),
        );
        if (PHP_VERSION_ID >= 80400 && method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }

        // 2.16 (database.mapping_type: xml): the bundle's entities from Resources/config/doctrine-xml, the stubs from attributes.
        if ($xmlMapping) {
            $chain = new MappingDriverChain();
            $chain->addDriver(new SimplifiedXmlDriver([WikiDoctrineMapping::xmlDirectory() => WikiDoctrineMapping::ENTITY_NAMESPACE]), WikiDoctrineMapping::ENTITY_NAMESPACE);
            $chain->addDriver(new AttributeDriver([__DIR__ . '/../Stub']), 'Nowo\\WikiBundle\\Tests\\Stub');
            $config->setMetadataDriverImpl($chain);
        }

        // An optional SQL log, for statement-count tests.
        if ($sqlLogger instanceof LoggerInterface) {
            $config->setMiddlewares([new LoggingMiddleware($sqlLogger)]);
        }

        $events = new EventManager();
        $events->addEventListener(Events::loadClassMetadata, new WikiMetadataListener(
            'wiki_spaces',
            'wiki_pages',
            'wiki_page_revisions',
            TestUserEntity::class,
            'wiki_page_links',
            'wiki_attachments',
            userReference: $userReference,
            publishedSpacesEnabled: $publishedSpaces,
            creatorOnlyEnabled: $creatorOnly,
        ));

        return new EntityManager(self::connection($config, $url ?? self::url()), $config, $events);
    }

    private static function connection(Configuration $config, ?string $url): Connection
    {
        if ($url === null) {
            return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        }

        $params     = (new DsnParser(['mysql' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse($url);
        $connection = DriverManager::getConnection($params, $config);
        // 1.37: DBAL 3 nests with savepoints only on request (DBAL 4 always does), as docs/HIGH-LOAD.md asks of hosts.
        if (method_exists($connection, 'setNestTransactionsWithSavepoints')) {
            $connection->setNestTransactionsWithSavepoints(true);
        }

        return $connection;
    }
}
