<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\App;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\HostFileResolverInterface;
use Nowo\MilkdownEditorBundle\NowoMilkdownEditorBundle;
use Nowo\SearchKitBundle\NowoSearchKitBundle;
use Nowo\SearchKitBundle\Test\QueryCounter;
use Nowo\SearchKitBundle\Test\QueryCountingMiddleware;
use Nowo\TiptapEditorBundle\NowoTiptapEditorBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Nowo\WikiBundle\Doctrine\WikiEntityManagerProvider;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\LinkPicker\WikiLinkTenantResolverInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceLocatorInterface;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Search\SearchKit\WikiPageSearchDefinition;
use Nowo\WikiBundle\Search\SearchKit\WikiPageSearchKitProvider;
use Nowo\WikiBundle\Search\SearchKit\WikiSearchKitAvailability;
use Nowo\WikiBundle\Space\WikiSpaceImportEventsInterface;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Tests\Support\RecordingQuotaListener;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\WikiBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function array_replace;
use function class_exists;
use function dirname;
use function md5;
use function serialize;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function sys_get_temp_dir;

use const PHP_VERSION_ID;

/**
 * Host kernel of the API tests: the bundle with `api.enabled`, the Milkdown editor (per-viewer render), and a stateless
 * firewall on the API's prefix. `$withFirewall` false: the host forgot it, and the API must fail closed.
 */
final class ApiKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $api `nowo_wiki.api`, merged over the test host's hooks
     * @param array<string, mixed> $wiki the rest of `nowo_wiki`
     * @param bool $legacySpaceChecker 1.29.1: the bundle's LegacyWikiSpaceAccessChecker decides (not the test host), behind
     *                                 a locator that finds spaces by slug only
     * @param bool $debug false for memory measurements (the debug collectors keep every request until kernel.reset)
     * @param bool $slugLocator 1.41: the web UI finds spaces by slug (the test host still decides every right), so the
     *                          wiki pages render for the API's test people
     */
    public function __construct(
        private readonly array $api = [],
        private readonly array $wiki = [],
        private readonly bool $withFirewall = true,
        private readonly bool $legacySpaceChecker = false,
        bool $debug = true,
        private readonly bool $slugLocator = false,
    ) {
        parent::__construct('test', $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new TwigExtraBundle();
        yield new SecurityBundle();
        yield new DoctrineBundle();
        yield new NowoUiKitBundle();
        yield new NowoFormKitBundle();
        yield new NowoTiptapEditorBundle();
        yield new NowoMilkdownEditorBundle();
        if ($this->searchKit()) {
            yield new NowoSearchKitBundle();
        }
        yield new WikiBundle();
    }

    /** 1.46: whether this kernel runs the wiki's SearchKit group (configured, and SearchKit >= 1.10.1 installed). */
    public function searchKit(): bool
    {
        return isset($this->wiki['search_kit_provider']) && class_exists(NowoSearchKitBundle::class) && WikiSearchKitAvailability::isAvailable();
    }

    public function getProjectDir(): string
    {
        return sys_get_temp_dir() . '/nowo-wiki-api';
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/' . md5(serialize([$this->api, $this->wiki, $this->withFirewall, $this->legacySpaceChecker, $this->slugLocator, $this->debug, WikiTestDatabase::url(), self::twinPorts()])) . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->getProjectDir() . '/log';
    }

    /** The SQLite file of this configuration (one per cache directory), unless WIKI_TEST_DATABASE_URL names a server. */
    public function databaseUrl(): string
    {
        return WikiTestDatabase::url() ?? 'sqlite:///' . $this->getCacheDir() . '/api.sqlite';
    }

    /** 1.36: whether the API host ports are asked through their framework-free twins (`WIKI_TEST_PORTS=twin`). */
    public static function twinPorts(): bool
    {
        return ($_SERVER['WIKI_TEST_PORTS'] ?? getenv('WIKI_TEST_PORTS')) === 'twin';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'api-test-secret',
            'test'                 => true,
            'http_method_override' => false,
            'router'               => ['utf8' => true],
            'csrf_protection'      => true,
            'form'                 => ['csrf_protection' => true],
            'session'              => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'rate_limiter'         => ['wiki_comments' => ['policy' => 'sliding_window', 'limit' => 1000, 'interval' => '1 minute'], 'wiki_kb_search' => ['policy' => 'fixed_window', 'limit' => 2, 'interval' => '1 hour'], 'wiki_tree_children' => ['policy' => 'sliding_window', 'limit' => 1000, 'interval' => '1 minute']],
        ]);
        $container->extension('security', [
            'providers' => ['app' => ['entity' => ['class' => TestUserEntity::class, 'property' => 'id']]],
            // 2.10.0: the client API's own stateless firewall, before the REST API's (`^/api/` matches it too).
            'firewalls' => ($this->withFirewall && isset($this->wiki['client_api']) ? ['wiki_client' => ['pattern' => '^/api/wiki-client/v1/', 'stateless' => true, 'provider' => 'app', 'custom_authenticators' => ['nowo_wiki.client_api.authenticator'], 'entry_point' => 'nowo_wiki.client_api.authenticator']] : [])
                + ($this->withFirewall ? ['wiki_api' => ['pattern' => '^/api/', 'stateless' => true, 'provider' => 'app', 'custom_authenticators' => ['app.api_firewall']]] : [])
                + ['main' => ['lazy' => true, 'provider' => 'app']],
        ]);
        $container->extension('doctrine', [
            'dbal' => ['url' => $this->databaseUrl(), 'logging' => true],
            'orm'  => ['mappings' => ['WikiTestStub' => [
                'type'      => 'attribute',
                'is_bundle' => false,
                'dir'       => dirname(__DIR__, 2) . '/Stub',
                'prefix'    => 'Nowo\\WikiBundle\\Tests\\Stub',
            ]]],
        ]);
        if (PHP_VERSION_ID >= 80400) {
            $container->extension('doctrine', ['orm' => ['enable_native_lazy_objects' => true]]);
        }
        $services = $container->services();
        $services->set('logger', RecordingLogger::class)->public();
        $services->set('app.api_host', ApiTestHost::class)->autowire()->public();
        // 2.10.0: the client API's host ports (family tokens, contexts, web URLs).
        $services->set('app.client_host', ApiClientHost::class)->autowire()->public();
        // 2.3: the public space segments of published-spaces tests (published_spaces.space_segment_resolver).
        $services->set('app.kb_segments', ApiPublishedSpaceSegments::class);
        // 2.2 (spec 004): the host's correlation provider; its id is ApiCorrelationProvider::$currentId (null: no id).
        $services->set('app.correlation', ApiCorrelationProvider::class)->public();
        $services->alias(CorrelationIdProviderInterface::class, 'app.correlation');
        // 1.36 (REQ-ARCH-001): WIKI_TEST_PORTS=twin asks every API host port through its framework-free twin.
        $hostPorts = 'app.api_host';
        $filesPort = 'app.api_files';
        if (self::twinPorts()) {
            $services->set('app.api_twin', ApiTwinHost::class)->args([service('app.api_host'), service(WikiEntityManagerProvider::class)])->public();
            $services->set('app.api_files_twin', ApiTwinFiles::class)->args([service('app.api_files'), service(WikiEntityManagerProvider::class)])->public();
            $hostPorts = 'app.api_twin';
            $filesPort = 'app.api_files_twin';
        }
        // 2.8: a comment level policy for the tests that set api.hooks.comment_level.
        $services->set('app.comment_level', ApiCommentLevelPolicy::class);
        $services->set('app.api_firewall', ApiFirewallAuthenticator::class)->args([service('app.api_host')]);
        if ($this->legacySpaceChecker || $this->slugLocator) {
            $services->set('app.slug_locator', ApiSlugLocator::class)->args([service(WikiSpaceRepositoryInterface::class)]);
            $services->alias(WikiSpaceLocatorInterface::class, 'app.slug_locator');
        }
        if (!$this->legacySpaceChecker) {
            $services->alias(WikiSpaceAccessCheckerInterface::class, $hostPorts);
        }
        $services->set('app.audit', ApiAuditRecorder::class)->public()->args([service('doctrine.dbal.default_connection')])
            ->tag('kernel.event_listener', ['event' => WikiEvents::API_WRITE, 'method' => 'record'])
            ->tag('kernel.event_listener', ['event' => WikiEvents::PAGE_SAVED, 'method' => 'saved'])
            ->tag('kernel.event_listener', ['event' => WikiEvents::COMMENT_CREATED, 'method' => 'commented']);
        $services->set('app.collab_store', ApiCollabStore::class)->args([service(WikiEntityManagerProvider::class)])->public();
        $services->set('app.collab_hub', ApiCollabHub::class)->public();
        $services->set('app.api_files', ApiTestFiles::class)->public();
        // 1.25: files referenced by plain URL (/files/<uuid>/…) resolve through the host's reach-aware resolver.
        $services->set('app.host_files', ApiHostFiles::class)->args([service(WikiEntityManagerProvider::class)]);
        $services->alias(HostFileResolverInterface::class, 'app.host_files');
        $container->extension('nowo_milkdown_editor', ['markdown' => [
            'host_schemes'       => ['beacon-file' => ['file' => '/files/{id}/original', 'image' => '/files/{id}/preview']],
            'host_url_patterns'  => [['pattern' => '^/files/(?<id>[0-9a-f-]{36})/(?:original|preview|thumb|s128|s64)$', 'scheme' => 'beacon-file']],
            'host_url_hosts'     => ['beacon.example'],
            'host_refused_links' => 'hidden',
        ]]);
        $services->set('app.pages', ApiPageRepository::class)->args([service(WikiEntityManagerProvider::class)]);
        $services->alias(WikiPageRepositoryInterface::class, 'app.pages');
        // 1.44: the tenants of the test people (search_kit_provider tests set team_membership_resolver: app.teams), and
        // the SearchKit group reachable from the tests (1.46: only with SearchKit >= 1.10.1 installed), with every SQL
        // statement counted (the query budget of SearchKit's contract kit).
        $services->set('app.teams', ApiTeamMembership::class);
        if ($this->searchKit()) {
            $services->alias('test.wiki_search_kit_provider', WikiPageSearchKitProvider::class)->public();
            $services->alias('test.wiki_search_definition', WikiPageSearchDefinition::class)->public();
            $services->set('app.search_kit_counter', QueryCounter::class)->public();
            $services->set('app.search_kit_counting', QueryCountingMiddleware::class)->args([service('app.search_kit_counter')])->tag('doctrine.middleware');
            // A host with its own tenants: the same keys for the spaces and the current tenant.
            $services->set('app.search_tenants', ApiSearchTenants::class);
            if (($this->wiki['search_kit_provider']['tenant_resolver'] ?? null) === 'app.search_tenants') {
                $services->alias(WikiLinkTenantResolverInterface::class, 'app.search_tenants');
            }
        }
        // 2.17.0: a host's decorator of the import events.
        $services->set('app.import_events', ApiImportEvents::class)->decorate(WikiSpaceImportEventsInterface::class)->args([service('.inner')]);
        $services->set('app.quota', RecordingQuotaListener::class)->public()
            ->tag('kernel.event_listener', ['event' => WikiEvents::QUOTA_CHECK, 'method' => 'onCheck']);
        $container->extension('nowo_wiki', array_replace([
            'user_class' => TestUserEntity::class,
            'editor'     => ['type' => 'milkdown'],
            'comments'   => ['enabled' => true, 'rate_limiter' => 'limiter.wiki_comments'],
            'history'    => ['timeline' => true],
            'tree'       => ['enabled' => true],
            'security'   => ['access_roles' => ['ROLE_USER']],
            // 2.8: a test's own hooks (comment_level) join the host's.
            'api' => ['hooks' => (array) ($this->api['hooks'] ?? []) + [
                'authenticator'   => $hostPorts,
                'directory'       => $hostPorts,
                'rate_limiter'    => $hostPorts,
                'plan_gate'       => $hostPorts,
                'users'           => $hostPorts,
                'wiki_management' => $hostPorts,
                'files'           => $filesPort,
            ]] + $this->api + ['enabled' => true],
        ], $this->wiki));
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', 'nowo_wiki');
        // 2.3: the anonymous routes of published spaces, when the test turns them on.
        if (($this->wiki['published_spaces']['enabled'] ?? false) === true) {
            $routes->import('.', 'nowo_wiki_published')->prefix('/kb');
        }
    }
}
