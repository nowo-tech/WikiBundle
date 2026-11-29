<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Published;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\AllowlistIconResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullPageResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullUserResolver;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Markdown\Milkdown\MilkdownWikiMarkdownRenderer;
use Nowo\WikiBundle\Markdown\WikiMarkdownRendererInterface;
use Nowo\WikiBundle\Markdown\WikiRenderContext;
use Nowo\WikiBundle\Published\WikiPagePublication;
use Nowo\WikiBundle\Published\WikiPublishedArticleSearchInterface;
use Nowo\WikiBundle\Published\WikiPublishedBodyRenderer;
use Nowo\WikiBundle\Published\WikiPublishedController;
use Nowo\WikiBundle\Published\WikiPublishedOwnerIdScopeResolver;
use Nowo\WikiBundle\Published\WikiPublishedPageResolver;
use Nowo\WikiBundle\Published\WikiPublishedPages;
use Nowo\WikiBundle\Published\WikiPublishedReaderInterface;
use Nowo\WikiBundle\Published\WikiPublishedRouteLoader;
use Nowo\WikiBundle\Published\WikiPublishedRoutes;
use Nowo\WikiBundle\Published\WikiPublishedScope;
use Nowo\WikiBundle\Published\WikiPublishedSpace;
use Nowo\WikiBundle\Published\WikiPublishedSpaceIndex;
use Nowo\WikiBundle\Published\WikiPublishedUrls;
use Nowo\WikiBundle\Published\WikiPublishVersionConflictException;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleAction;
use Nowo\WikiBundle\Space\WikiSpaceStateException;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

use function str_repeat;

/**
 * 2.3 (spec 005): the published-spaces parts that need no database — value objects, the default scope resolver, public
 * URLs without routes, the route loader, the public page resolver outside a render and the public body's edge cases.
 */
final class WikiPublishedPartsTest extends TestCase
{
    public function testScopeRefusesAnEmptyOrTooLongOwner(): void
    {
        self::assertSame('t-1', (new WikiPublishedScope(WikiSpaceOwnerScope::Team, 't-1'))->ownerScopeId);
        foreach (['', str_repeat('x', 65)] as $owner) {
            try {
                new WikiPublishedScope(WikiSpaceOwnerScope::Team, $owner);
                self::fail('Expected an invalid scope.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testOwnerIdResolverMapsSegmentsOfItsKindOnly(): void
    {
        $resolver = new WikiPublishedOwnerIdScopeResolver(WikiSpaceOwnerScope::User);
        self::assertEquals(new WikiPublishedScope(WikiSpaceOwnerScope::User, 'u.1'), $resolver->resolve('u.1'));
        self::assertNull($resolver->resolve('-x'));
        self::assertNull($resolver->resolve('a/b'));
        self::assertSame('u.1', $resolver->segment(new WikiPublishedScope(WikiSpaceOwnerScope::User, 'u.1')));
        self::assertNull($resolver->segment(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'u.1')));
        self::assertNull($resolver->segment(new WikiPublishedScope(WikiSpaceOwnerScope::User, 'has space')));
    }

    public function testUrlsWithoutGeneratorOrRoutesOrSegmentAreNull(): void
    {
        $page = $this->page(new WikiSpace('kb', 'KB', WikiSpaceOwnerScope::Team, 't-1'), 'faq');
        $none = new WikiPublishedUrls(new WikiPublishedOwnerIdScopeResolver());
        self::assertSame(['scope' => 't-1', 'spaceSlug' => 'kb', 'pageSlug' => 'faq'], $none->pageParameters($page));
        self::assertNull($none->pageUrl($page));
        self::assertNull($none->spaceUrl($page->getSpace()));

        $noRoutes = new WikiPublishedUrls(new WikiPublishedOwnerIdScopeResolver(), new UrlGenerator(new RouteCollection(), new RequestContext()));
        self::assertNull($noRoutes->pageUrl($page));

        $userPage = $this->page(new WikiSpace('kb', 'KB', WikiSpaceOwnerScope::User, 'u-1'), 'faq');
        self::assertNull($none->pageParameters($userPage));
        self::assertNull($none->pageUrl($userPage));
        self::assertNull($none->spaceUrl($userPage->getSpace()));
    }

    public function testRouteLoaderLoadsOnceAndSupportsItsType(): void
    {
        $loader = new WikiPublishedRouteLoader();
        self::assertTrue($loader->supports('.', 'nowo_wiki_published'));
        self::assertFalse($loader->supports('.', 'nowo_wiki'));
        $routes = $loader->load('.');
        self::assertSame('/{scope}/{spaceSlug}/{pageSlug}', $routes->get(WikiPublishedRoutes::PAGE)?->getPath());
        self::assertSame(['GET', 'HEAD'], $routes->get(WikiPublishedRoutes::SPACES)?->getMethods());
        $this->expectException(RuntimeException::class);
        $loader->load('.');
    }

    public function testPageResolverResolvesNothingOutsideARender(): void
    {
        $resolver = new WikiPublishedPageResolver(
            new WikiPublishedPages($this->createStub(EntityManagerInterface::class)),
            new WikiPublishedUrls(new WikiPublishedOwnerIdScopeResolver()),
            new WikiRenderContext(),
        );
        self::assertSame([], $resolver->resolvePages(['a']));
        self::assertSame([], $resolver->resolvePages([]));
    }

    public function testQueriesWithNothingToLookForAnswerAtOnce(): void
    {
        $pages = new WikiPublishedPages($this->createStub(EntityManagerInterface::class));
        $space = new WikiSpace('kb', 'KB', WikiSpaceOwnerScope::Team, 't-1');
        self::assertNull($pages->space(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 't-1'), ''));
        self::assertNull($pages->page($space, ''));
        self::assertSame([], $pages->pagesByIds(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 't-1'), []));
        self::assertSame([], $pages->matching([$space], ' ', true, 10));
        self::assertSame([], $pages->matching([], 'x', true, 10));
        self::assertSame([], $pages->matching([$space], 'x', true, 0));
    }

    public function testBodyOfAnHtmlRevisionWithoutRouterKeepsItsLinksButNoAttachment(): void
    {
        $page     = $this->page(new WikiSpace('kb', 'KB', WikiSpaceOwnerScope::Team, 't-1'), 'faq');
        $revision = new WikiPageRevision($page, 1, '<p><a href="/tools/wiki/spaces/kb/pages/x">x</a><img src="/a/attachments/0b6b1c2e-1111-4222-8333-944455556666" alt="f"><img src="/logo.png" alt="l"></p>', null);
        $body     = $this->body($this->createStub(WikiMarkdownRendererInterface::class));

        $html = $body->render($page, $revision);

        self::assertStringContainsString('href="/tools/wiki/spaces/kb/pages/x"', $html);
        self::assertStringNotContainsString('0b6b1c2e', $html);
        self::assertStringContainsString('/logo.png', $html);
        self::assertSame('see /tools/wiki/spaces/kb/pages/x', $body->publicText($page->getSpace(), 'see /tools/wiki/spaces/kb/pages/x'), 'without a router nothing is matched');
    }

    public function testBodyOfAMarkdownRevisionWithAPlainRendererOrOverTheLimits(): void
    {
        $page  = $this->page(new WikiSpace('kb', 'KB', WikiSpaceOwnerScope::Team, 't-1'), 'faq');
        $plain = $this->createStub(WikiMarkdownRendererInterface::class);
        $plain->method('render')->willReturn('<p>neutral</p>');
        self::assertSame('<p>neutral</p>', $this->body($plain)->render($page, new WikiPageRevision($page, 1, '', null, 'neutral')));

        $milkdown = new MilkdownWikiMarkdownRenderer(['max_input_length' => 20], new NullPageResolver(), new NullUserResolver(), new AllowlistIconResolver('/i.svg', []));
        $html     = $this->body($milkdown)->render($page, new WikiPageRevision($page, 1, '', null, '[[wiki:0b6b1c2e-1111-4222-8333-944455556666]] long enough'));
        self::assertSame('<p><em>This content is too large to show here.</em></p>', $html);
        // Without a public page resolver the public render is the neutral one: links hidden.
        $neutral = new MilkdownWikiMarkdownRenderer([], new NullPageResolver(), new NullUserResolver(), new AllowlistIconResolver('/i.svg', []));
        self::assertStringContainsString('nowo-md-ref--hidden', $neutral->renderForPublic('[[wiki:0b6b1c2e-1111-4222-8333-944455556666]]'));
    }

    public function testPrivateLinkMatchingEdgeCases(): void
    {
        $routes = new RouteCollection();
        $routes->add('private_page', new Route('/wiki/{spaceSlug}/pages/{pageSlug}', ['_controller' => 'Nowo\\WikiBundle\\Controller\\WikiManageController::pageView']));
        $routes->add('private_index', new Route('/wiki', ['_controller' => 'Nowo\\WikiBundle\\Controller\\WikiManageController::index']));
        $routes->add('host', new Route('/host', ['_controller' => 'App\\Controller\\Host::index']));
        $routes->add('closure', new Route('/closure', ['_controller' => [self::class, 'x']]));
        $context = new RequestContext('/index.php', 'GET', 'kb.test');
        $page    = $this->page(new WikiSpace('kb', 'KB', WikiSpaceOwnerScope::Team, 't-1'), 'faq');
        $body    = new WikiPublishedBodyRenderer(
            $this->createStub(WikiMarkdownRendererInterface::class),
            new WikiHtmlSanitizer(),
            new WikiRenderContext(),
            new WikiPublishedPages($this->createStub(EntityManagerInterface::class)),
            new WikiPublishedUrls(new WikiPublishedOwnerIdScopeResolver()),
            new UrlMatcher($routes, $context),
        );
        $html = $body->render($page, new WikiPageRevision($page, 1, '<p><a href="https://kb.test">root</a> <a href="/index.php/missing">missing</a> <a href="/index.php/host">host</a> <a href="/closure">closure</a> <a href="https://KB.test/index.php/wiki?a=1">private</a> see https://example.org/y.</p>', null));

        self::assertStringContainsString('href="https://kb.test"', $html);
        self::assertStringContainsString('href="/index.php/missing"', $html);
        self::assertStringContainsString('href="/index.php/host"', $html);
        self::assertStringContainsString('href="/closure"', $html);
        self::assertStringContainsString(' private see https://example.org/y.</p>', $html, 'a link to the private wiki index reads as text; other URLs stay');
    }

    public function testControllerWithoutMaxAgeAsksToRevalidate(): void
    {
        $index  = new WikiPublishedSpaceIndex(new WikiPublishedSpace('kb', 'KB', null, new DateTimeImmutable()), []);
        $reader = $this->createStub(WikiPublishedReaderInterface::class);
        $reader->method('space')->willReturn($index);
        $controller = new WikiPublishedController(
            $reader,
            $this->createStub(WikiPublishedArticleSearchInterface::class),
            new WikiPublishedOwnerIdScopeResolver(),
            new Environment(new ArrayLoader(['@NowoWikiBundle/published/space.html.twig' => '{{ index.space.name }}'])),
            $this->createStub(FormFactoryInterface::class),
            maxAge: 0,
        );

        $response = $controller->space(new Request(), 't-1', 'kb');

        self::assertSame('KB', $response->getContent());
        self::assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
    }

    public function testValueObjectsAndMessages(): void
    {
        $publication = new WikiPagePublication('p', 's', null, 3, false);
        self::assertFalse($publication->isPublished());
        self::assertSame('The page publication changed meanwhile (version 4, expected 3).', (new WikiPublishVersionConflictException(3, 4))->getMessage());
        self::assertSame('Bring the space back before publishing it.', (new WikiSpaceStateException(WikiSpaceStateException::ARCHIVED, WikiSpaceLifecycleAction::Publish))->getMessage());
        self::assertSame('Bring the space back before publishing its pages.', (new WikiSpaceStateException(WikiSpaceStateException::ARCHIVED, WikiSpaceLifecycleAction::PublishPage))->getMessage());
        $snapshot = new WikiSpaceSnapshot('id', 'kb', 'KB', WikiSpaceOwnerScope::Team, 't', new DateTimeImmutable(), new DateTimeImmutable(), publishedAt: new DateTimeImmutable());
        self::assertTrue($snapshot->isPublished());

        $space = new WikiSpace('kb', 'KB', WikiSpaceOwnerScope::Team, 't-1');
        $space->changePublished(true);
        $first = $space->getPublishedAt();
        $space->changePublished(true);
        self::assertSame($first, $space->getPublishedAt());
        $space->changePublished(false);
        self::assertFalse($space->isPublished());
    }

    private function body(WikiMarkdownRendererInterface $renderer): WikiPublishedBodyRenderer
    {
        return new WikiPublishedBodyRenderer(
            $renderer,
            new WikiHtmlSanitizer(),
            new WikiRenderContext(),
            new WikiPublishedPages($this->createStub(EntityManagerInterface::class)),
            new WikiPublishedUrls(new WikiPublishedOwnerIdScopeResolver()),
        );
    }

    private function page(WikiSpace $space, string $slug): WikiPage
    {
        return new WikiPage($space, $slug, 'Title ' . $slug);
    }
}
