<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\DependencyInjection;

use LogicException;
use Nowo\WikiBundle\Api\Hook\ConfiguredWikiApiCommentLevelPolicy;
use Nowo\WikiBundle\Api\Hook\WikiApiCommentLevelPolicyInterface;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientContextPolicyInterface;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientPrincipalResolverInterface;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientTokenRevokerInterface;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientWebUrlResolverInterface;
use Nowo\WikiBundle\ClientApi\NullWikiClientWebUrlResolver;
use Nowo\WikiBundle\ClientApi\Security\WikiClientApiListener;
use Nowo\WikiBundle\ClientApi\WikiClientCommentLevelPolicy;
use Nowo\WikiBundle\DependencyInjection\WikiExtension;
use Nowo\WikiBundle\Routing\WikiRouteLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function str_starts_with;

/**
 * 2.10.0: `client_api.*` registers nothing without a principal resolver, and refuses to build without the REST API, a
 * context policy or with prefixes that overlap.
 */
final class WikiExtensionClientApiTest extends TestCase
{
    private const API = ['enabled' => true, 'hooks' => ['authenticator' => 'app.auth', 'directory' => 'app.dir']];

    public function testOffRegistersNothing(): void
    {
        $container = $this->load(self::API, []);

        foreach ($container->getDefinitions() as $id => $definition) {
            self::assertFalse(str_starts_with($id, 'Nowo\\WikiBundle\\ClientApi\\') && !$definition->hasTag('container.excluded'), $id);
        }
        self::assertFalse($container->hasDefinition('nowo_wiki.client_api.authenticator'));
        self::assertFalse($container->hasParameter('nowo_wiki.client_api.prefix'));
        self::assertNull($container->getDefinition(WikiRouteLoader::class)->getArguments()['$clientApiPrefix'] ?? null);
    }

    public function testOnWiresThePortsTheAuthenticatorAndTheRoutes(): void
    {
        $container = $this->load(self::API, ['principal_resolver' => 'app.tokens', 'context_policy' => 'app.contexts']);

        self::assertSame('app.tokens', (string) $container->getAlias(WikiClientPrincipalResolverInterface::class));
        self::assertSame('app.contexts', (string) $container->getAlias(WikiClientContextPolicyInterface::class));
        self::assertSame(NullWikiClientWebUrlResolver::class, (string) $container->getAlias(WikiClientWebUrlResolverInterface::class));
        self::assertTrue($container->hasDefinition('nowo_wiki.client_api.authenticator'));
        self::assertTrue($container->hasDefinition(WikiClientApiListener::class));
        self::assertSame('/api/wiki-client/v1', $container->getParameter('nowo_wiki.client_api.prefix'));
        self::assertSame('X-Beacon-Context', $container->getParameter('nowo_wiki.client_api.context_header'));
        self::assertSame('/api/wiki-client/v1', $container->getDefinition(WikiRouteLoader::class)->getArgument('$clientApiPrefix'));

        self::assertFalse($container->getParameter('nowo_wiki.client_api.server_logout'));
        self::assertFalse($container->hasAlias(WikiClientTokenRevokerInterface::class));
        self::assertNull($container->getParameter('nowo_wiki.client_api.base_url'));
        // The client's comment step decorates the host's policy.
        self::assertSame(WikiClientCommentLevelPolicy::class, (string) $container->getAlias(WikiApiCommentLevelPolicyInterface::class));
        self::assertSame(ConfiguredWikiApiCommentLevelPolicy::class, (string) $container->getDefinition(WikiClientCommentLevelPolicy::class)->getArgument('$inner'));

        $hosted = $this->load(self::API, ['principal_resolver' => 'a', 'context_policy' => 'c', 'web_url_resolver' => 'w', 'token_revoker' => 'r', 'base_url' => 'https://wiki.example:8443/app', 'prefix' => '/desktop/wiki', 'context_header' => 'X-Tenant']);
        self::assertSame('r', (string) $hosted->getAlias(WikiClientTokenRevokerInterface::class));
        self::assertTrue($hosted->getParameter('nowo_wiki.client_api.server_logout'));
        self::assertSame('https://wiki.example:8443/app', $hosted->getParameter('nowo_wiki.client_api.base_url'));
        $own = $this->load(['hooks' => ['authenticator' => 'a', 'directory' => 'd', 'comment_level' => 'app.level']] + self::API, ['principal_resolver' => 'a', 'context_policy' => 'c']);
        self::assertSame('app.level', (string) $own->getDefinition(WikiClientCommentLevelPolicy::class)->getArgument('$inner'));
        self::assertSame('w', (string) $hosted->getAlias(WikiClientWebUrlResolverInterface::class));
        self::assertSame('/desktop/wiki', $hosted->getParameter('nowo_wiki.client_api.prefix'));
        self::assertSame('X-Tenant', $hosted->getParameter('nowo_wiki.client_api.context_header'));
    }

    public function testTheRestApiIsRequired(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('nowo_wiki.client_api needs nowo_wiki.api.enabled');
        $this->load([], ['principal_resolver' => 'a', 'context_policy' => 'c']);
    }

    public function testTheContextPolicyIsRequired(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs client_api.context_policy');
        $this->load(self::API, ['principal_resolver' => 'a']);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function overlapping(): iterable
    {
        yield 'client under the REST API' => ['/api/wiki/v1', '/api/wiki/v1/client'];
        yield 'REST API under the client' => ['/api/wiki/v1', '/api/wiki'];
        yield 'the same prefix' => ['/api/wiki/v1', '/api/wiki/v1'];
    }

    #[DataProvider('overlapping')]
    public function testOverlappingPrefixesAreRefused(string $api, string $client): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must not overlap');
        $this->load(['prefix' => $api] + self::API, ['principal_resolver' => 'a', 'context_policy' => 'c', 'prefix' => $client]);
    }

    public function testASiblingPrefixIsAccepted(): void
    {
        $container = $this->load(['prefix' => '/api/wiki'] + self::API, ['principal_resolver' => 'a', 'context_policy' => 'c', 'prefix' => '/api/wiki-client']);

        self::assertSame('/api/wiki-client', $container->getParameter('nowo_wiki.client_api.prefix'));
    }

    public function testThePrefixMustBeAPath(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->load(self::API, ['prefix' => 'api/wiki-client/']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function badBaseUrls(): iterable
    {
        yield 'relative' => ['/app'];
        yield 'trailing slash' => ['https://wiki.example/'];
        yield 'query' => ['https://wiki.example/?a=1'];
        yield 'another scheme' => ['javascript://wiki.example'];
        yield 'userinfo' => ['https://user@wiki.example'];
        yield 'plain http' => ['http://wiki.example'];
        yield 'plain http look-alike of localhost' => ['http://localhost.evil.example'];
        yield 'plain http on another loopback name' => ['http://127.0.0.1.evil.example'];
    }

    public function testPlainHttpIsAcceptedOnlyForLocalhost(): void
    {
        foreach (['http://localhost', 'http://localhost:8080/app', 'http://127.0.0.1:8000'] as $url) {
            $container = $this->load(self::API, ['principal_resolver' => 'a', 'context_policy' => 'c', 'base_url' => $url]);
            self::assertSame($url, $container->getParameter('nowo_wiki.client_api.base_url'));
        }
    }

    #[DataProvider('badBaseUrls')]
    public function testTheBaseUrlMustBeAnAbsoluteUrl(string $url): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->load(self::API, ['base_url' => $url]);
    }

    public function testTheContextHeaderMustBeAHeaderName(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->load(self::API, ['context_header' => 'X Context']);
    }

    /**
     * @param array<string, mixed> $api
     * @param array<string, mixed> $client
     */
    private function load(array $api, array $client): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', true);
        (new WikiExtension())->load([['user_class' => 'App\\Entity\\User', 'api' => $api, 'client_api' => $client]], $container);

        return $container;
    }
}
