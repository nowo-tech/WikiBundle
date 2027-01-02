<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\DependencyInjection;

use LogicException;
use Nowo\WikiBundle\Controller\WikiManageController;
use Nowo\WikiBundle\Controller\WikiPreviewController;
use Nowo\WikiBundle\Controller\WikiTreeBulkController;
use Nowo\WikiBundle\Controller\WikiTreeChildrenController;
use Nowo\WikiBundle\DependencyInjection\WikiExtension;
use Nowo\WikiBundle\LinkPicker\WikiLinkTenantResolverInterface;
use Nowo\WikiBundle\LinkPicker\WikiTenantPathsLinkTenantResolver;
use Nowo\WikiBundle\Preview\NullWikiPersonCardProvider;
use Nowo\WikiBundle\Preview\WikiPagePreviewService;
use Nowo\WikiBundle\Preview\WikiPersonCardProviderInterface;
use Nowo\WikiBundle\Preview\WikiPersonCards;
use Nowo\WikiBundle\QuickAccess\WikiReadableSpaces;
use Nowo\WikiBundle\Template\DoctrineWikiTemplateStore;
use Nowo\WikiBundle\Template\WikiTemplateErasureListener;
use Nowo\WikiBundle\Template\WikiTemplates;
use Nowo\WikiBundle\Tree\WikiTreeBulk;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * 2.12.0: `preview` (the hover preview) and `tree.multi_select` (the bulk actions of the tree) — off by default (no
 * routes, null controller services), a required rate limiter, the host's person card provider and tenant port.
 */
final class WikiExtensionPreviewBulkTest extends TestCase
{
    public function testOffByDefault(): void
    {
        $container = $this->load([]);

        /** @var array<string, mixed> $routes */
        $routes = $container->getParameter('nowo_wiki.routes');
        self::assertArrayNotHasKey('page_preview', $routes);
        self::assertArrayNotHasKey('person_preview', $routes);
        self::assertArrayNotHasKey('space_tree_bulk', $routes);
        self::assertFalse($container->hasDefinition(WikiPagePreviewService::class));
        self::assertFalse($container->hasDefinition(WikiTreeBulk::class));
        self::assertNull($container->getDefinition(WikiPreviewController::class)->getArgument('$previews'));
        self::assertNull($container->getDefinition(WikiTreeBulkController::class)->getArgument('$bulk'));
        self::assertSame(100, $container->getParameter('nowo_wiki.tree.max_batch'));

        // multi_select without the tree is off too.
        $noTree = $this->load(['tree' => ['multi_select' => true, 'context_menu' => true]]);
        self::assertFalse($noTree->hasDefinition(WikiTreeBulk::class));
    }

    public function testThePreviewWiresItsServicesAndRoutes(): void
    {
        $container = $this->load(['preview' => ['enabled' => true, 'rate_limiter' => 'limiter.wiki_preview', 'excerpt_length' => 120]]);

        /** @var array<string, array{path: string, name: string}> $routes */
        $routes = $container->getParameter('nowo_wiki.routes');
        self::assertSame('/tools/wiki/spaces/{spaceSlug}/preview/{pageId}', $routes['page_preview']['path']);
        self::assertSame('nowo_wiki_person_preview', $routes['person_preview']['name']);
        self::assertSame(120, $container->getDefinition(WikiPagePreviewService::class)->getArgument('$excerptLength'));
        self::assertSame(NullWikiPersonCardProvider::class, (string) $container->getAlias(WikiPersonCardProviderInterface::class));
        self::assertSame(WikiTenantPathsLinkTenantResolver::class, (string) $container->getAlias(WikiLinkTenantResolverInterface::class));
        self::assertSame(WikiPersonCardProviderInterface::class, (string) $container->getDefinition(WikiPersonCards::class)->getArgument('$provider'));
        $controller = $container->getDefinition(WikiPreviewController::class);
        self::assertSame(WikiPagePreviewService::class, (string) $controller->getArgument('$previews'));
        self::assertSame(WikiPersonCards::class, (string) $controller->getArgument('$people'));
        self::assertSame('limiter.wiki_preview', (string) $controller->getArgument('$rateLimiter'));
        // Audit ZLF-I-3 / ZLF-I-4: the reader's wikis for previews across wikis; the page view asks whether mentions are marked.
        self::assertTrue($container->hasDefinition(WikiReadableSpaces::class));
        self::assertSame(WikiReadableSpaces::class, (string) $container->getDefinition(WikiPagePreviewService::class)->getArgument('$readableSpaces'));
        self::assertSame(WikiPersonCards::class, (string) $container->getDefinition(WikiManageController::class)->getArgument('$personCards'));
    }

    public function testAHostPersonCardProviderAndTenantPortWin(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        $container->setDefinition('app.people', new Definition(NullWikiPersonCardProvider::class));
        $container->setAlias(WikiPersonCardProviderInterface::class, 'app.people');
        $container->setDefinition('app.tenants', new Definition(WikiTenantPathsLinkTenantResolver::class));
        $container->setAlias(WikiLinkTenantResolverInterface::class, 'app.tenants');
        (new WikiExtension())->load([['user_class' => 'App\\Entity\\User', 'preview' => ['enabled' => true, 'rate_limiter' => 'limiter.x']]], $container);

        self::assertSame('app.people', (string) $container->getAlias(WikiPersonCardProviderInterface::class));
        self::assertFalse($container->hasDefinition(NullWikiPersonCardProvider::class));
        self::assertSame('app.tenants', (string) $container->getAlias(WikiLinkTenantResolverInterface::class));
        $tenants = $container->getDefinition(WikiPagePreviewService::class)->getArgument('$tenants');
        self::assertInstanceOf(Reference::class, $tenants);
    }

    public function testThePreviewNeedsARateLimiter(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs a rate limiter');
        $this->load(['preview' => ['enabled' => true]]);
    }

    public function testMultiSelectWiresTheBulkService(): void
    {
        $container = $this->load([
            'tree'          => ['enabled' => true, 'context_menu' => true, 'multi_select' => true, 'max_batch' => 25, 'bulk_rate_limiter' => 'limiter.wiki_tree_bulk'],
            'import_export' => ['enabled' => true],
        ]);

        /** @var array<string, array{path: string, name: string}> $routes */
        $routes = $container->getParameter('nowo_wiki.routes');
        self::assertSame('nowo_wiki_space_tree_bulk', $routes['space_tree_bulk']['name']);
        $bulk = $container->getDefinition(WikiTreeBulk::class);
        self::assertInstanceOf(Reference::class, $bulk->getArgument('$exporter'));
        self::assertInstanceOf(Reference::class, $bulk->getArgument('$archives'));
        self::assertInstanceOf(Reference::class, $bulk->getArgument('$pageService'));
        $controller = $container->getDefinition(WikiTreeBulkController::class);
        self::assertSame(WikiTreeBulk::class, (string) $controller->getArgument('$bulk'));
        self::assertSame(25, $controller->getArgument('$maxBatch'));
        self::assertSame('limiter.wiki_tree_bulk', (string) $controller->getArgument('$rateLimiter'));
        self::assertSame(25, $container->getParameter('nowo_wiki.tree.max_batch'));
        self::assertSame('%nowo_wiki.tree.max_batch%', $container->getDefinition(WikiManageController::class)->getArgument('$treeMaxBatch'));

        $plain = $this->load(['tree' => ['enabled' => true, 'context_menu' => true, 'multi_select' => true, 'bulk_rate_limiter' => 'limiter.x'], 'import_export' => ['enabled' => false]]);
        self::assertNull($plain->getDefinition(WikiTreeBulk::class)->getArgument('$exporter'));
        self::assertNull($plain->getDefinition(WikiTreeBulk::class)->getArgument('$archives'));
    }

    public function testMultiSelectNeedsARateLimiter(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('tree.bulk_rate_limiter');
        $this->load(['tree' => ['enabled' => true, 'context_menu' => true, 'multi_select' => true]]);
    }

    public function testTheLazyTreeNeedsARateLimiter(): void
    {
        // 2.19 (audit ZWC-2): the limiter of tree/children is required, like tree.bulk_rate_limiter.
        $container = $this->load(['tree' => ['enabled' => true, 'lazy' => true, 'children_rate_limiter' => 'limiter.wiki_tree_children']]);
        self::assertSame('limiter.wiki_tree_children', (string) $container->getDefinition(WikiTreeChildrenController::class)->getArgument('$rateLimiter'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('tree.children_rate_limiter');
        $this->load(['tree' => ['enabled' => true, 'lazy' => true]]);
    }

    public function testTheTemplateErasureIsWiredWithTheFeatureOffToo(): void
    {
        // 2.19 (audit ZWC-3): the table stays in the schema with templates.enabled off, so the erasure and the export
        // keep covering it while it exists (the store checks that it is there).
        foreach ([false, true] as $enabled) {
            $container = $this->load(['templates' => ['enabled' => $enabled]]);
            self::assertSame(!$enabled, $container->getDefinition(DoctrineWikiTemplateStore::class)->getArgument('$onlyIfTableExists'));
            self::assertTrue($container->hasDefinition(WikiTemplateErasureListener::class));
            self::assertSame($enabled, $container->hasDefinition(WikiTemplates::class));
        }
    }

    public function testMultiSelectNeedsTheContextMenu(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('tree.context_menu');
        $this->load(['tree' => ['enabled' => true, 'multi_select' => true]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        $loader = new WikiExtension();
        $loader->load([['user_class' => 'App\\Entity\\User'] + $config], $container);

        return $container;
    }
}
