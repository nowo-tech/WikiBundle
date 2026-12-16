<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Controller;

use Doctrine\ORM\EntityManager;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\AllowlistIconResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullPageResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullUserResolver;
use Nowo\WikiBundle\Controller\WikiPreviewController;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\LinkPicker\WikiLinkTenantResolverInterface;
use Nowo\WikiBundle\Markdown\Milkdown\MilkdownWikiMarkdownRenderer;
use Nowo\WikiBundle\Markdown\WikiRenderContext;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessResolverInterface;
use Nowo\WikiBundle\Preview\WikiPagePreviewService;
use Nowo\WikiBundle\Preview\WikiPersonCard;
use Nowo\WikiBundle\Preview\WikiPersonCardProviderInterface;
use Nowo\WikiBundle\Preview\WikiPersonCards;
use Nowo\WikiBundle\QuickAccess\WikiReadableSpaces;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\FixedSpaceLocator;
use Nowo\WikiBundle\Tests\Support\SqliteWikiEntityManager;
use Nowo\WikiBundle\Tests\Support\WikiControllerContainerBuilder;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\User\UserInterface;

use function in_array;
use function json_decode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * 2.12.0: the hover preview endpoints. Whatever the reader may not see answers byte for byte like a missing page.
 */
final class WikiPreviewControllerTest extends TestCase
{
    private const MISSING = '00000000-0000-4000-8000-000000000000';

    private EntityManager $em;

    private WikiSpace $space;

    private WikiSpace $sibling;

    private WikiSpace $foreign;

    private WikiPage $page;

    private WikiPage $secret;

    private WikiPage $archived;

    private WikiPage $siblingPage;

    private WikiPage $foreignPage;

    private WikiPage $html;

    private WikiPage $empty;

    protected function setUp(): void
    {
        $this->em       = SqliteWikiEntityManager::create();
        $this->space    = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 't1');
        $this->sibling  = new WikiSpace('ops', 'Operations', WikiSpaceOwnerScope::Team, 't1');
        $this->foreign  = new WikiSpace('acme', 'Acme', WikiSpaceOwnerScope::Team, 't2');
        $this->page     = $this->page($this->space, 'guide', 'Install guide', "## Set up\n\nRun **make** now. " . str_repeat('word ', 80));
        $this->secret   = $this->page($this->space, 'secret', 'Secret plan', 'Hidden body');
        $this->archived = $this->page($this->space, 'old', 'Old page', 'Old body');
        $this->archived->archive();
        $this->siblingPage = $this->page($this->sibling, 'runbook', "Run\u{202E}book", 'Ops body');
        $this->foreignPage = $this->page($this->foreign, 'other', 'Other tenant', 'Foreign body');
        $this->html        = $this->page($this->space, 'html', 'HTML page', null, '<p>Stored <script>alert(1)</script>text</p>');
        $this->empty       = new WikiPage($this->space, 'empty', 'Empty');
        foreach ([$this->space, $this->sibling, $this->foreign, $this->empty] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
    }

    public function testAReadablePageIsPreviewedFromTheRenderedText(): void
    {
        $response = $this->controller()->page($this->request(), 'eng', $this->page->getId());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('Cookie', $response->headers->get('Vary'));
        $data = $this->json($response);
        self::assertSame($this->page->getId(), $data['id']);
        self::assertSame('Install guide', $data['title']);
        self::assertSame('Engineering', $data['space']);
        self::assertIsString($data['excerpt']);
        self::assertStringStartsWith('Set up Run make', $data['excerpt']);
        self::assertStringNotContainsString('<', $data['excerpt']);
        self::assertStringNotContainsString('**', $data['excerpt']);
        self::assertSame(200, mb_strlen($data['excerpt']));
        self::assertStringEndsWith('…', $data['excerpt']);
        self::assertArrayHasKey('updated_at', $data);
    }

    public function testStoredHtmlIsSanitizedAndAnEmptyPageHasNoExcerpt(): void
    {
        $controller = $this->controller();

        self::assertSame('Stored text', $this->json($controller->page($this->request(), 'eng', $this->html->getId()))['excerpt']);
        self::assertSame('', $this->json($controller->page($this->request(), 'eng', $this->empty->getId()))['excerpt']);
    }

    public function testASameTenantPageOfAnotherReadableWikiIsPreviewedWithoutFormatCharacters(): void
    {
        $data = $this->json($this->controller()->page($this->request(), 'eng', $this->siblingPage->getId()));

        self::assertSame('Run book', $data['title']);
        self::assertSame('Operations', $data['space']);
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function hidden(): iterable
    {
        yield 'missing page' => ['missing'];
        yield 'unreadable page' => ['secret'];
        yield 'archived page' => ['archived'];
        yield 'other tenant' => ['foreign'];
        yield 'not an id' => ['not-an-id'];
        yield 'uppercase twin' => ['upper'];
        yield 'missing wiki' => ['page', 'nope'];
        yield 'unreadable sibling wiki' => ['sibling', 'eng', 'no-sibling'];
        yield 'no list role' => ['page', 'eng', 'no-list'];
        yield 'no tenant port' => ['sibling', 'eng', 'no-tenants'];
        yield 'archived wiki' => ['sibling', 'eng', 'archived-wiki'];
        yield 'trashed wiki' => ['sibling', 'eng', 'trashed-wiki'];
        // Audit ZLF-I-3: a same-tenant wiki the reader may view but that is not one of their wikis, or no such list.
        yield 'not one of the reader\'s wikis' => ['sibling', 'eng', 'not-member'];
        yield 'no readable spaces' => ['sibling', 'eng', 'no-readable-spaces'];
    }

    /**
     * Denied, missing, archived, cross-tenant: the same status, body and headers as a missing page.
     */
    #[DataProvider('hidden')]
    public function testWhatIsNotShownAnswersExactlyLikeAMissingPage(string $which, string $slug = 'eng', string $variant = ''): void
    {
        if ($variant === 'archived-wiki') {
            $this->sibling->changeArchived(true);
        }
        if ($variant === 'trashed-wiki') {
            $this->sibling->moveToTrash('batch', 'u', 1);
        }
        $id = match ($which) {
            'missing'  => self::MISSING,
            'secret'   => $this->secret->getId(),
            'archived' => $this->archived->getId(),
            'foreign'  => $this->foreignPage->getId(),
            'sibling'  => $this->siblingPage->getId(),
            'upper'    => strtoupper($this->page->getId()),
            'page'     => $this->page->getId(),
            default    => $which,
        };
        $controller = $this->controller(sibling: $variant !== 'no-sibling', list: $variant !== 'no-list', tenants: $variant !== 'no-tenants', member: $variant !== 'not-member', readable: $variant !== 'no-readable-spaces');

        $expected = $controller->page($this->request(), 'eng', self::MISSING);
        $actual   = $controller->page($this->request(), $slug, $id);

        self::assertSame(404, $actual->getStatusCode());
        self::assertSame($expected->getContent(), $actual->getContent());
        self::assertSame('{"error":"not_found"}', $actual->getContent());
        $headers = static fn (Response $r): array => [$r->headers->get('Cache-Control'), $r->headers->get('Vary'), $r->headers->get('Content-Type'), $r->headers->get('X-Content-Type-Options')];
        self::assertSame($headers($expected), $headers($actual));
    }

    public function testThePersonCardIsCleanedAndAnUnknownPersonIsNotFound(): void
    {
        $controller = $this->controller();

        $response = $controller->person($this->request(), 'eng', 'ada');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(['name' => 'Ada Lovelace', 'subtitle' => 'Engineering', 'avatar_url' => 'https://cdn.example/ada.png', 'url' => null], $this->json($response));

        $missing = $controller->page($this->request(), 'eng', self::MISSING);
        foreach (['bob', 'bad handle', 'ada'] as $handle) {
            $answer = $controller->person($this->request(), $handle === 'ada' ? 'nope' : 'eng', $handle);
            self::assertSame(404, $answer->getStatusCode());
            self::assertSame($missing->getContent(), $answer->getContent());
        }
    }

    public function testOffIsNotFound(): void
    {
        $controller = new WikiPreviewController($this->guard());
        WikiControllerContainerBuilder::bind($controller, new TestUser());

        try {
            $controller->page($this->request(), 'eng', $this->page->getId());
            self::fail('404 expected');
        } catch (NotFoundHttpException) {
        }
        $this->expectException(NotFoundHttpException::class);
        $controller->person($this->request(), 'eng', 'ada');
    }

    public function testAUserIsRequired(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->controller(user: false)->page($this->request(), 'eng', $this->page->getId());
    }

    public function testAnUntrustedTokenIsNoUser(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->controller(trusted: false)->person($this->request(), 'eng', 'ada');
    }

    public function testACrossSiteRequestIsRefused(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->controller()->page($this->request(['HTTP_SEC_FETCH_SITE' => 'cross-site']), 'eng', $this->page->getId());
    }

    public function testAForeignOriginIsRefused(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->controller()->page($this->request(['HTTP_ORIGIN' => 'https://evil.example']), 'eng', $this->page->getId());
    }

    public function testSameOriginHeadersPass(): void
    {
        $response = $this->controller()->page($this->request(['HTTP_SEC_FETCH_SITE' => 'none', 'HTTP_ORIGIN' => 'http://localhost']), 'eng', $this->page->getId());

        self::assertSame(200, $response->getStatusCode());
    }

    public function testJsonMustBeAccepted(): void
    {
        $controller = $this->controller();

        self::assertSame(406, $controller->page($this->request(['HTTP_ACCEPT' => 'text/html']), 'eng', $this->page->getId())->getStatusCode());
        self::assertSame(406, $controller->person($this->request(['HTTP_ACCEPT' => 'text/html']), 'eng', 'ada')->getStatusCode());
    }

    public function testTheRateLimiterAnswers429WithRetryAfter(): void
    {
        $controller = $this->controller(limit: 1);

        self::assertSame(200, $controller->page($this->request(), 'eng', $this->page->getId())->getStatusCode());
        $refused = $controller->page($this->request(), 'eng', $this->page->getId());
        self::assertSame(429, $refused->getStatusCode());
        self::assertGreaterThanOrEqual(1, (int) $refused->headers->get('Retry-After'));
        self::assertSame('no-store, private', $refused->headers->get('Cache-Control'));
        self::assertSame(429, $controller->person($this->request(), 'eng', 'ada')->getStatusCode());
    }

    public function testCutAndFormatCharacters(): void
    {
        self::assertSame('abc', WikiPagePreviewService::cut('abc', 3));
        self::assertSame('ab…', WikiPagePreviewService::cut('abcd', 3));
        self::assertSame('a b c', WikiPagePreviewService::withoutFormatCharacters("a\u{200B}b\n\tc"));
    }

    private function page(WikiSpace $space, string $slug, string $title, ?string $markdown, string $html = ''): WikiPage
    {
        $page     = new WikiPage($space, $slug, $title);
        $revision = new WikiPageRevision($page, 1, $html, null, $markdown);
        $page->setCurrentRevision($revision);
        $this->em->persist($page);
        $this->em->persist($revision);

        return $page;
    }

    /** The reader's wikis (the tenant / team resolver): all three, or without the sibling wiki. */
    private function memberships(bool $member): WikiSpaceAccessResolverInterface
    {
        $spaces = $member ? [$this->space, $this->sibling, $this->foreign] : [$this->space, $this->foreign];

        return new class($spaces) implements WikiSpaceAccessResolverInterface {
            /** @param list<WikiSpace> $spaces */
            public function __construct(private readonly array $spaces)
            {
            }

            public function listSpacesForUser(UserInterface $user): array
            {
                return $this->spaces;
            }

            public function canAccessSpace(UserInterface $user, WikiSpace $space): bool
            {
                return in_array($space, $this->spaces, true);
            }
        };
    }

    private function guard(bool $sibling = true): WikiSpaceGuard
    {
        return new WikiSpaceGuard(
            new FixedSpaceLocator($this->space, $this->sibling, $this->foreign),
            new CallbackSpaceAccessChecker(fn (WikiAction $action, WikiSpace $space, ?WikiPage $page): bool => $page !== $this->secret
                && ($sibling || $space !== $this->sibling)),
        );
    }

    private function controller(bool $user = true, bool $trusted = true, int $limit = 100, bool $sibling = true, bool $list = true, bool $tenants = true, bool $member = true, bool $readable = true): WikiPreviewController
    {
        $guard  = $this->guard($sibling);
        $access = $this->createStub(WikiAccessCheckerInterface::class);
        $access->method('canList')->willReturn($list);
        $tenantPort = new class implements WikiLinkTenantResolverInterface {
            public function tenantOf(WikiSpaceSnapshot $space): ?string
            {
                return $space->ownerScopeId === '' ? null : $space->ownerScopeId;
            }
        };
        $previews = new WikiPagePreviewService(
            new DoctrineOrmWikiPageRepository($this->em),
            $guard,
            $access,
            new MilkdownWikiMarkdownRenderer([], new NullPageResolver(), new NullUserResolver(), new AllowlistIconResolver('/i.svg', [])),
            new WikiHtmlSanitizer(),
            new WikiRenderContext(),
            $tenants ? $tenantPort : null,
            readableSpaces: $readable ? new WikiReadableSpaces($access, $this->memberships($member), new CallbackSpaceAccessChecker(fn (WikiAction $action, WikiSpace $space, ?WikiPage $page): bool => $sibling || $space !== $this->sibling), $tenantPort) : null,
        );
        $people = new WikiPersonCards(new class implements WikiPersonCardProviderInterface {
            public function card(WikiUserRef $viewer, string $handle, WikiSpaceSnapshot $space): ?WikiPersonCard
            {
                return $handle === 'ada' ? new WikiPersonCard("Ada\u{200B}Lovelace", 'Engineering', 'https://cdn.example/ada.png', 'javascript:alert(1)') : null;
            }
        });
        $limiter    = new RateLimiterFactory(['id' => 'preview', 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 minute'], new InMemoryStorage());
        $controller = new WikiPreviewController($guard, $previews, $people, $limiter, $trusted ? null : new WikiTokenGuard(new RequestStack([new Request()])));
        WikiControllerContainerBuilder::bind($controller, $user ? new TestUser() : null);

        return $controller;
    }

    /**
     * @param array<string, string> $server
     */
    private function request(array $server = []): Request
    {
        return Request::create('/p', 'GET', [], [], [], $server + ['HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        /* @var array<string, mixed> */
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
