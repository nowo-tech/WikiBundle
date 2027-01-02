<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Controller;

use Doctrine\ORM\EntityManager;
use Nowo\WikiBundle\Controller\WikiTreeChildrenController;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiTrashRepository;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\FixedSpaceLocator;
use Nowo\WikiBundle\Tests\Support\WikiControllerContainerBuilder;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Nowo\WikiBundle\Tree\WikiLazyTreeUi;
use Nowo\WikiBundle\Tree\WikiTreeLazyLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_column;
use function in_array;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * 2.19 (WK-LAZY-TREE): `tree/children` without a kernel — the transport checks, the rate limit, the role gate, the
 * "more" row, the menu and drag keys per right. The host-kernel path is LazyTreeWebTest.
 */
final class WikiTreeChildrenControllerTest extends TestCase
{
    private const ROUTES = [
        'page_view'           => ['path' => '/p', 'name' => 'page_view'],
        'space_tree_children' => ['path' => '/c', 'name' => 'children'],
        'page_archive'        => ['path' => '/a', 'name' => 'archive'],
        'page_unarchive'      => ['path' => '/u', 'name' => 'unarchive'],
    ];

    private EntityManager $em;

    private WikiSpace $space;

    private WikiPage $root;

    private WikiPage $child;

    /** @var list<WikiAction> actions the checker refuses */
    private array $refused = [];

    protected function setUp(): void
    {
        $this->em    = WikiTestDatabase::create();
        $this->space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 't1');
        $this->root  = new WikiPage($this->space, 'root', 'Root');
        $this->child = new WikiPage($this->space, 'child', 'Child');
        $this->child->moveTo($this->root, 0);
        $this->child->setIcon('emoji:🚀', ['emoji', 'tabler']);
        $grand = new WikiPage($this->space, 'grand', 'Grand');
        $grand->moveTo($this->child, 0);
        foreach ([$this->space, $this->root, $this->child, $grand] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->close();
    }

    public function testTheRowsOfAParentWithTheMenuAndTheDragKeys(): void
    {
        $response = $this->controller(contextMenu: true, movable: true)->children($this->request(), 'eng');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $rows = $this->json($response);
        self::assertSame(['Child'], array_column($rows, 'label'));
        self::assertSame('🚀', $rows[0]['icon']);
        self::assertSame('emoji:🚀', $rows[0]['itemAttr']['data-wiki-icon']);
        self::assertSame('/generated/children', $rows[0]['childrenUrl']);
        self::assertTrue($rows[0]['hasChildren']);
        self::assertSame(WikiLazyTreeUi::ACTIONS_KEY, $rows[0]['actions']);
        self::assertTrue($rows[0]['draggable']);
    }

    public function testTheMenuNeedsOneOfItsRights(): void
    {
        // Archive alone gives the menu (edit refused).
        $this->refused = [WikiAction::Edit];
        self::assertSame(WikiLazyTreeUi::ACTIONS_KEY, $this->json($this->controller(contextMenu: true, movable: true)->children($this->request(), 'eng'))[0]['actions']);
        self::assertFalse($this->json($this->controller(contextMenu: true, movable: true)->children($this->request(), 'eng'))[0]['draggable']);

        // Delete alone (the trash) gives it too.
        $this->refused = [WikiAction::Edit, WikiAction::Archive];
        $pages         = new DoctrineOrmWikiPageRepository($this->em);
        $trash         = new WikiTrashService($pages, new DoctrineOrmWikiTrashRepository($this->em), $pages, new EventDispatcher());
        self::assertSame(WikiLazyTreeUi::ACTIONS_KEY, $this->json($this->controller(contextMenu: true, trash: $trash)->children($this->request(), 'eng'))[0]['actions']);
        self::assertFalse($this->json($this->controller(contextMenu: true)->children($this->request(), 'eng'))[0]['actions']);

        // No right, or tree.context_menu off: no menu.
        $this->refused = [WikiAction::Edit, WikiAction::Archive, WikiAction::Delete];
        self::assertFalse($this->json($this->controller(contextMenu: true, trash: $trash)->children($this->request(), 'eng'))[0]['actions']);
        $this->refused = [];
        self::assertFalse($this->json($this->controller()->children($this->request(), 'eng'))[0]['actions']);
    }

    public function testACutBranchEndsWithTheMoreRow(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $extra = new WikiPage($this->space, 'extra-' . $i, 'Extra ' . $i);
            $extra->moveTo($this->root, $i + 1);
            $this->em->persist($extra);
        }
        $this->em->flush();

        $rows = $this->json($this->controller(maxTreePages: 2)->children($this->request(), 'eng'));
        self::assertCount(2, $rows, 'one row and the more row');
        self::assertSame('wiki.tree.more_pages', $rows[1]['label']);
        self::assertSame(WikiLazyTreeUi::MORE_PREFIX . $this->root->getId(), $rows[1]['id']);

        $rows = $this->json($this->controller(maxTreePages: 2, translator: false)->children($this->request(), 'eng'));
        self::assertSame('More pages…', $rows[1]['label']);
    }

    public function testEveryRefusalIsTheSameNotFound(): void
    {
        $expected = (string) WikiTreeChildrenController::notFound()->getContent();
        foreach ([
            [$this->request([]), 'eng', true],
            [$this->request(['parent' => 'not-a-uuid']), 'eng', true],
            [$this->request(['parent' => ['x']]), 'eng', true],
            [$this->request(['parent' => '00000000-0000-4000-8000-000000000000']), 'eng', true],
            [$this->request(), 'nope', true],
            [$this->request(), 'eng', false],
        ] as [$request, $slug, $list]) {
            $response = $this->controller(canList: $list)->children($request, $slug);
            self::assertSame(404, $response->getStatusCode());
            self::assertSame($expected, (string) $response->getContent());
        }
        // security.allow_unauthenticated: the list role gate is not asked.
        self::assertSame(200, $this->controller(canList: false, allowUnauthenticated: true)->children($this->request(), 'eng')->getStatusCode());
    }

    public function testTheTransportChecks(): void
    {
        self::assertSame(406, $this->controller()->children($this->request(null, ['HTTP_ACCEPT' => 'text/html']), 'eng')->getStatusCode());
        self::assertSame(200, $this->controller()->children($this->request(null, ['HTTP_SEC_FETCH_SITE' => 'none']), 'eng')->getStatusCode());
        self::assertSame(200, $this->controller()->children($this->request(null, ['HTTP_ORIGIN' => 'http://localhost']), 'eng')->getStatusCode());

        foreach ([['HTTP_SEC_FETCH_SITE' => 'cross-site'], ['HTTP_ORIGIN' => 'https://evil.example']] as $server) {
            try {
                $this->controller()->children($this->request([], $server), 'eng');
                self::fail('Cross-origin answered.');
            } catch (AccessDeniedHttpException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testWithoutATrustedUserItIsForbidden(): void
    {
        try {
            $this->controller(user: false)->children($this->request(), 'eng');
            self::fail('Anonymous answered.');
        } catch (AccessDeniedHttpException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(AccessDeniedHttpException::class);
        $this->controller(trusted: false)->children($this->request(), 'eng');
    }

    public function testWhileTheLazyTreeIsOffItIsNotFound(): void
    {
        try {
            $this->controller(loader: false)->children($this->request(), 'eng');
            self::fail('Answered without a loader.');
        } catch (NotFoundHttpException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(NotFoundHttpException::class);
        $this->controller(ui: false)->children($this->request(), 'eng');
    }

    public function testTheRateLimitIsA429WithRetryAfter(): void
    {
        $limiter    = new RateLimiterFactory(['id' => 'children', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage());
        $controller = $this->controller(limiter: $limiter);

        self::assertSame(200, $controller->children($this->request(), 'eng')->getStatusCode());
        $limited = $controller->children($this->request(), 'eng');
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $limited->getStatusCode());
        self::assertGreaterThanOrEqual(1, (int) $limited->headers->get('Retry-After'));
        self::assertSame(['error' => 'rate_limited'], $this->json($limited));
    }

    private function controller(
        bool $contextMenu = false,
        bool $movable = false,
        ?WikiTrashService $trash = null,
        int $maxTreePages = 500,
        bool $translator = true,
        bool $canList = true,
        bool $allowUnauthenticated = false,
        bool $user = true,
        bool $trusted = true,
        bool $loader = true,
        bool $ui = true,
        ?RateLimiterFactory $limiter = null,
    ): WikiTreeChildrenController {
        $checker = new CallbackSpaceAccessChecker(fn (WikiAction $action, WikiSpace $space, ?WikiPage $page): bool => !in_array($action, $this->refused, true));
        $guard   = new WikiSpaceGuard(new FixedSpaceLocator($this->space), $checker);
        $roles   = $this->createStub(WikiAccessCheckerInterface::class);
        $roles->method('canList')->willReturn($canList);
        $roles->method('canEdit')->willReturn(true);
        $roles->method('canArchive')->willReturn(true);
        $controller = new WikiTreeChildrenController(
            $guard,
            $roles,
            self::ROUTES,
            $loader ? new WikiTreeLazyLoader(new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0), $checker, $maxTreePages) : null,
            $ui ? new WikiLazyTreeUi($guard, $roles) : null,
            $limiter,
            $translator ? new class implements TranslatorInterface {
                public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
                {
                    return $id;
                }

                public function getLocale(): string
                {
                    return 'en';
                }
            } : null,
            $contextMenu,
            $movable,
            $trash,
            $trusted ? null : new WikiTokenGuard(new RequestStack([new Request()])),
            $allowUnauthenticated,
        );
        WikiControllerContainerBuilder::bind($controller, $user ? new TestUser() : null);

        return $controller;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $server
     */
    private function request(?array $query = null, array $server = []): Request
    {
        return Request::create('/c', 'GET', $query ?? ['parent' => $this->root->getId()], [], [], $server + ['HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function json(Response $response): array
    {
        /* @var list<array<string, mixed>> */
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
