<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\DependencyInjection;

use Nowo\WikiBundle\DependencyInjection\WikiExtension;
use Nowo\WikiBundle\Doctrine\WikiMetadataListener;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Markdown\Milkdown\MilkdownWikiMarkdownRenderer;
use Nowo\WikiBundle\Published\WikiPublicationOperationsInterface;
use Nowo\WikiBundle\Published\WikiPublishedArticleSearchInterface;
use Nowo\WikiBundle\Published\WikiPublishedController;
use Nowo\WikiBundle\Published\WikiPublishedOwnerIdScopeResolver;
use Nowo\WikiBundle\Published\WikiPublishedPageResolver;
use Nowo\WikiBundle\Published\WikiPublishedReaderInterface;
use Nowo\WikiBundle\Published\WikiPublishedRouteLoader;
use Nowo\WikiBundle\Published\WikiPublishedScopeResolverInterface;
use Nowo\WikiBundle\Published\WikiPublishedSlugSpaceSegmentResolver;
use Nowo\WikiBundle\Published\WikiPublishedSpaceSegmentResolverInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * 2.3 (spec 005): `published_spaces` registers nothing while off (no column either) and, on, the public ports, the
 * scope resolver (the default or the host's), the public Milkdown environment, the controller and the route loader.
 */
final class WikiExtensionPublishedSpacesTest extends TestCase
{
    public function testOffRegistersNothing(): void
    {
        $container = $this->load([]);

        foreach ([WikiPublishedReaderInterface::class, WikiPublishedArticleSearchInterface::class, WikiPublicationOperationsInterface::class, WikiPublishedScopeResolverInterface::class] as $alias) {
            self::assertFalse($container->hasAlias($alias), $alias);
        }
        self::assertFalse($container->hasDefinition(WikiPublishedRouteLoader::class));
        self::assertFalse($container->getDefinition(WikiMetadataListener::class)->getArgument('$publishedSpacesEnabled'));
    }

    public function testOnRegistersThePortsControllerAndLoader(): void
    {
        $container = $this->load(['published_spaces' => ['enabled' => true, 'owner_scope_type' => 'user', 'max_age' => 60, 'layout' => 'base.html.twig'], 'editor' => ['type' => 'milkdown']]);

        foreach ([WikiPublishedReaderInterface::class, WikiPublishedArticleSearchInterface::class, WikiPublicationOperationsInterface::class] as $alias) {
            self::assertTrue($container->getAlias($alias)->isPublic(), $alias);
        }
        self::assertSame(WikiPublishedOwnerIdScopeResolver::class, (string) $container->getAlias(WikiPublishedScopeResolverInterface::class));
        self::assertSame(WikiPublishedSlugSpaceSegmentResolver::class, (string) $container->getAlias(WikiPublishedSpaceSegmentResolverInterface::class));
        self::assertSame(WikiSpaceOwnerScope::User, $container->getDefinition(WikiPublishedOwnerIdScopeResolver::class)->getArgument('$ownerScopeType'));
        self::assertEquals(new Reference(WikiPublishedPageResolver::class), $container->getDefinition(MilkdownWikiMarkdownRenderer::class)->getArgument('$publicPages'));
        $controller = $container->getDefinition(WikiPublishedController::class);
        self::assertSame('base.html.twig', $controller->getArgument('$layout'));
        self::assertSame(60, $controller->getArgument('$maxAge'));
        self::assertNull($controller->getArgument('$searchRateLimiter'));
        self::assertTrue($container->getDefinition(WikiPublishedRouteLoader::class)->hasTag('routing.loader'));
        self::assertTrue($container->getDefinition(WikiMetadataListener::class)->getArgument('$publishedSpacesEnabled'));
    }

    public function testHostScopeResolver(): void
    {
        $container = $this->load(['published_spaces' => ['enabled' => true, 'scope_resolver' => 'app.kb_scopes', 'space_segment_resolver' => 'app.kb_segments', 'search_rate_limiter' => 'limiter.kb', 'search_min_length' => 4]]);
        self::assertSame('app.kb_segments', (string) $container->getAlias(WikiPublishedSpaceSegmentResolverInterface::class));
        self::assertEquals(new Reference('limiter.kb'), $container->getDefinition(WikiPublishedController::class)->getArgument('$searchRateLimiter'));
        self::assertSame(4, $container->getDefinition(WikiPublishedController::class)->getArgument('$searchMinLength'));

        self::assertSame('app.kb_scopes', (string) $container->getAlias(WikiPublishedScopeResolverInterface::class));
        self::assertFalse($container->hasDefinition(WikiPublishedOwnerIdScopeResolver::class));
        self::assertFalse($container->hasDefinition(WikiPublishedPageResolver::class), 'no Milkdown, no public page resolver');
        self::assertSame('@NowoWikiBundle/published/layout.html.twig', $container->getDefinition(WikiPublishedController::class)->getArgument('$layout'));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new WikiExtension())->load([['user_class' => 'App\\Entity\\User'] + $config], $container);

        return $container;
    }
}
