<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Published;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\AllowlistIconResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullPageResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullUserResolver;
use Nowo\WikiBundle\Controller\WikiManageController;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Markdown\Milkdown\MilkdownWikiMarkdownRenderer;
use Nowo\WikiBundle\Markdown\WikiMarkdownRendererInterface;
use Nowo\WikiBundle\Markdown\WikiRenderContext;
use Nowo\WikiBundle\Published\WikiPagePublication;
use Nowo\WikiBundle\Published\WikiPrivatePathPatterns;
use Nowo\WikiBundle\Published\WikiPrivatePathsException;
use Nowo\WikiBundle\Published\WikiPublishedArticleSearchInterface;
use Nowo\WikiBundle\Published\WikiPublishedBodyRenderer;
use Nowo\WikiBundle\Published\WikiPublishedController;
use Nowo\WikiBundle\Published\WikiPublishedLinkScrubber;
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
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

use function getmypid;
use function ini_get;
use function ini_set;
use function str_repeat;
use function sys_get_temp_dir;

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
        self::assertSame([], $pages->pagesBySlugs([], ['x']));
        self::assertSame([], $pages->pagesBySlugs([$space], []));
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

    public function testScrubberFailsClosedWithoutPrivateRoutes(): void
    {
        $pages = new WikiPublishedPages($this->createStub(EntityManagerInterface::class));
        $urls  = new WikiPublishedUrls(new WikiPublishedOwnerIdScopeResolver());
        $space = new WikiSpace('kb', 'KB', WikiSpaceOwnerScope::Team, 't-1');
        $scope = new WikiPublishedScope(WikiSpaceOwnerScope::Team, 't-1');
        $none  = new WikiPublishedLinkScrubber($pages, $urls, new WikiPrivatePathPatterns(null, '/nonexistent'));
        foreach ([static fn (): string => $none->scrubHtml($space, '<p>/tools/wiki/x</p>'), static fn (): array => $none->scrubTexts($scope, ['/tools/wiki/x'])] as $call) {
            try {
                $call();
                self::fail('Expected a refusal (audit ZEM-v2-M1: never unscrubbed).');
            } catch (WikiPrivatePathsException) {
                self::addToAssertionCount(1);
            }
        }

        // Private routes but no router to match with: every reference is hidden (deny by default).
        $routes = new RouteCollection();
        $routes->add('private_index', new Route('/tools/wiki', ['_controller' => WikiManageController::class . '::index']));
        $dir = sys_get_temp_dir() . '/wiki-scrub-' . getmypid();
        (new WikiPrivatePathPatterns(new Router(new ClosureLoader(), static fn (): RouteCollection => $routes), $dir))->warmUp($dir);
        $blind = new WikiPublishedLinkScrubber($pages, $urls, new WikiPrivatePathPatterns(null, $dir));
        self::assertSame('<p>see Content not visible.</p>', $blind->scrubHtml($space, '<p>see https://x.example/tools/wiki/.</p>'));
        self::assertSame(['see .'], $blind->scrubTexts($scope, ['see /tools/wiki/.']));
        self::assertSame('<p>nothing private</p>', $blind->scrubHtml($space, '<p>nothing private</p>'));

        // A reference matched by a route that is not one of the private ones is hidden too.
        $other = new RouteCollection();
        $other->add('other', new Route('/tools/wiki/x', ['_controller' => 'App\\Controller\\Other::index']));
        $matched = new WikiPublishedLinkScrubber($pages, $urls, new WikiPrivatePathPatterns(null, $dir), new UrlMatcher($other, new RequestContext()));
        self::assertSame(['go '], $matched->scrubTexts($scope, ['go /tools/wiki/x']));
    }

    public function testAFailingRegexRefusesInsteadOfReturningTheInput(): void
    {
        $routes = new RouteCollection();
        $routes->add('private_index', new Route('/tools/wiki/spaces/{spaceSlug}', ['_controller' => WikiManageController::class . '::space']));
        $dir = sys_get_temp_dir() . '/wiki-pcre-' . getmypid();
        (new WikiPrivatePathPatterns(new Router(new ClosureLoader(), static fn (): RouteCollection => $routes), $dir))->warmUp($dir);
        $scrubber = new WikiPublishedLinkScrubber(
            new WikiPublishedPages($this->createStub(EntityManagerInterface::class)),
            new WikiPublishedUrls(new WikiPublishedOwnerIdScopeResolver()),
            new WikiPrivatePathPatterns(null, $dir),
        );
        $space = new WikiSpace('kb', 'KB', WikiSpaceOwnerScope::Team, 't-1');
        $text  = str_repeat('https://a.example/tools/wiki/space ', 200);
        $jit   = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            foreach ([static fn (): string => $scrubber->scrubHtml($space, '<p>' . $text . '</p>'), static fn (): array => $scrubber->scrubTexts(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 't-1'), [$text])] as $call) {
                try {
                    $call();
                    self::fail('Expected a refusal (audit ZEM-v3-L1).');
                } catch (WikiPrivatePathsException $refusal) {
                    self::assertStringContainsString('regular expression failed', $refusal->getMessage());
                }
            }
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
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

    public function testLimiterKeyGroupsIpv6By64(): void
    {
        self::assertSame('unknown', WikiPublishedController::clientKey(null));
        self::assertSame('unknown', WikiPublishedController::clientKey(''));
        self::assertSame('203.0.113.7', WikiPublishedController::clientKey('203.0.113.7'));
        self::assertSame('v6:20010db885a30001', WikiPublishedController::clientKey('2001:db8:85a3:1::8a2e:370:7334'));
        self::assertSame(WikiPublishedController::clientKey('2001:db8:85a3:1::1'), WikiPublishedController::clientKey('2001:db8:85a3:1:ffff::2'));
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
        return new WikiPublishedBodyRenderer($renderer, new WikiHtmlSanitizer(), new WikiRenderContext());
    }

    private function page(WikiSpace $space, string $slug): WikiPage
    {
        return new WikiPage($space, $slug, 'Title ' . $slug);
    }
}
