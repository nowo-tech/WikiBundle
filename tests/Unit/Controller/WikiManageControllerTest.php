<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\AllowlistIconResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullPageResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullUserResolver;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\AreaNav;
use Nowo\UiKitBundle\View\AreaNavItem;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\WikiBundle\Ai\NullWikiAiAssistant;
use Nowo\WikiBundle\Ai\WikiAiAnswer;
use Nowo\WikiBundle\Backlink\WikiBacklinks;
use Nowo\WikiBundle\Collaboration\WikiCollabPublisherInterface;
use Nowo\WikiBundle\Collaboration\WikiCollabService;
use Nowo\WikiBundle\Comment\WikiCommentService;
use Nowo\WikiBundle\Comment\WikiCommentsPanel;
use Nowo\WikiBundle\Controller\WikiManageController;
use Nowo\WikiBundle\Dto\WikiImportReport;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageReference;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiQuotaCheckEvent;
use Nowo\WikiBundle\Event\WikiSpaceAccessChangedEvent;
use Nowo\WikiBundle\History\WikiAuthorLabel;
use Nowo\WikiBundle\History\WikiHistoryTimeline;
use Nowo\WikiBundle\History\WikiRenderedRevisionDiff;
use Nowo\WikiBundle\Interchange\Json\WikiImportUrls;
use Nowo\WikiBundle\Interchange\Json\WikiJsonExportImporter;
use Nowo\WikiBundle\Interchange\Json\WikiJsonExportReader;
use Nowo\WikiBundle\Interchange\Json\WikiProseMirrorMarkdownWriter;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Interchange\WikiDocumentExporter;
use Nowo\WikiBundle\Interchange\WikiDocumentImporter;
use Nowo\WikiBundle\Interchange\WikiDocumentTreeReader;
use Nowo\WikiBundle\Interchange\WikiFormatDetector;
use Nowo\WikiBundle\Interchange\WikiFrontMatterParser;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\LinkPicker\WikiTenantPathsLinkTenantResolver;
use Nowo\WikiBundle\Markdown\Milkdown\MilkdownWikiMarkdownRenderer;
use Nowo\WikiBundle\Markdown\WikiMarkdownRenderer;
use Nowo\WikiBundle\Markdown\WikiMarkdownRendererInterface;
use Nowo\WikiBundle\Markdown\WikiRevisionBodyRenderer;
use Nowo\WikiBundle\Markdown\WikiViewerMarkdownRendererInterface;
use Nowo\WikiBundle\Panel\SessionWikiPanelStateStore;
use Nowo\WikiBundle\Panel\WikiTreeRail;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiAiAssistantInterface;
use Nowo\WikiBundle\Port\Internal\WikiCollabSubscriberAuthorizerInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessResolverInterface;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccess;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccessStore;
use Nowo\WikiBundle\QuickAccess\WikiReadableSpaces;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\WikiCommentRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiPageRevisionRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiRevisionLabelRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Routing\WikiTenantPaths;
use Nowo\WikiBundle\Search\WikiSearchScopeListener;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Service\WikiPageTreeBuilder;
use Nowo\WikiBundle\Service\WikiQuotaGate;
use Nowo\WikiBundle\Service\WikiRevisionDiffService;
use Nowo\WikiBundle\Service\WikiSearchService;
use Nowo\WikiBundle\Service\WikiUnknownFormatException;
use Nowo\WikiBundle\Space\WikiSpaceAccessEvents;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\EpochInMemoryCollabStateStore;
use Nowo\WikiBundle\Tests\Support\FixedSpaceLocator;
use Nowo\WikiBundle\Tests\Support\InMemoryCollabStateStore;
use Nowo\WikiBundle\Tests\Support\SqliteWikiEntityManager;
use Nowo\WikiBundle\Tests\Support\WikiControllerContainerBuilder;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Ui\WikiPageFactory;
use Nowo\WikiBundle\Ui\WikiPages;
use Nowo\WikiBundle\Util\WikiSlugger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Throwable;
use ZipArchive;

use function array_column;
use function array_diff;
use function array_filter;
use function array_keys;
use function array_slice;
use function array_values;
use function iterator_to_array;
use function sort;

use const JSON_THROW_ON_ERROR;

final class WikiManageControllerTest extends TestCase
{
    /** @var array<string, array{path: string, name: string}> */
    private array $routes;

    /** @var array<string, string> */
    private array $templates;

    protected function setUp(): void
    {
        $this->routes = [
            'index'        => ['path' => '/tools/wiki', 'name' => 'nowo_wiki_index'],
            'space'        => ['path' => '/tools/wiki/spaces/{spaceSlug}', 'name' => 'nowo_wiki_space'],
            'page_view'    => ['path' => '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}', 'name' => 'nowo_wiki_page_view'],
            'page_edit'    => ['path' => '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/edit', 'name' => 'nowo_wiki_page_edit'],
            'page_new'     => ['path' => '/tools/wiki/spaces/{spaceSlug}/pages/new', 'name' => 'nowo_wiki_page_new'],
            'page_history' => ['path' => '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/history', 'name' => 'nowo_wiki_page_history'],
            'page_diff'    => ['path' => '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/diff', 'name' => 'nowo_wiki_page_diff'],
            'page_archive' => ['path' => '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/archive', 'name' => 'nowo_wiki_page_archive'],
            'search'       => ['path' => '/tools/wiki/search', 'name' => 'nowo_wiki_search'],
            'ai_ask'       => ['path' => '/tools/wiki/ask', 'name' => 'nowo_wiki_ai_ask'],
            'space_export' => ['path' => '/tools/wiki/spaces/{spaceSlug}/export', 'name' => 'nowo_wiki_space_export'],
            'space_import' => ['path' => '/tools/wiki/spaces/{spaceSlug}/import', 'name' => 'nowo_wiki_space_import'],
        ];
        $this->templates = [
            'layout'       => '@NowoWikiBundle/layout.html.twig',
            'index'        => '@NowoWikiBundle/manage/index.html.twig',
            'space'        => '@NowoWikiBundle/manage/space.html.twig',
            'page_view'    => '@NowoWikiBundle/manage/page_view.html.twig',
            'page_edit'    => '@NowoWikiBundle/manage/page_edit.html.twig',
            'page_history' => '@NowoWikiBundle/manage/page_history.html.twig',
            'page_diff'    => '@NowoWikiBundle/manage/page_diff.html.twig',
            'search'       => '@NowoWikiBundle/manage/search.html.twig',
            'ai_ask'       => '@NowoWikiBundle/manage/ai_ask.html.twig',
        ];
    }

    public function testIndexListsSpaces(): void
    {
        $user  = new TestUser();
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->index();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('@NowoWikiBundle/manage/index.html.twig', (string) $response->getContent());
    }

    public function testIndexHasNoPaginationWhenEverySpaceFitsOnOnePage(): void
    {
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1')]);

        $twig       = $this->capturingTwig();
        $controller = $this->controller(spaceAccessResolver: $resolver);
        WikiControllerContainerBuilder::bind($controller, new TestUser(), ['twig' => $twig]);

        $controller->index();
        self::assertInstanceOf(ListPage::class, $twig->context['page']);
        self::assertNull($twig->context['page']->pagination);
    }

    public function testSearchSpaceIsHiddenWhenTenantOnly(): void
    {
        $space    = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $tenants = [['path' => '/projects/{spaceSlug}/wiki', 'name_prefix' => 'app_', 'slug_requirement' => '[a-z]+']];

        foreach ([[false, 'choice'], [true, 'hidden']] as [$tenantOnly, $prefix]) {
            $twig       = $this->capturingTwig();
            $controller = $this->controller(spaceAccessResolver: $resolver, tenantPaths: new WikiTenantPaths($tenants, [], $tenantOnly));
            WikiControllerContainerBuilder::bind($controller, new TestUser('user-1'), ['twig' => $twig]);

            $controller->search(Request::create('/search?space=eng&q=deploy'));
            $filters = $twig->context['page']->filters;
            self::assertInstanceOf(FormView::class, $filters);
            self::assertContains($prefix, $filters->children['space']->vars['block_prefixes']);
            self::assertSame('eng', $filters->children['space']->vars['value']);
            // 1.12: the query field has its own label; the placeholder text stays the placeholder.
            self::assertSame('wiki.search.query', $filters->children['q']->vars['label']);
            self::assertSame('wiki.search.placeholder', $filters->children['q']->vars['attr']['placeholder']);
        }
    }

    /** 1.21 search.scope: space (the listener set spaceSlug): no "all spaces" choice, the space stays a hidden field. */
    public function testSearchSpaceIsHiddenWithTheSpaceScope(): void
    {
        $space    = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $twig       = $this->capturingTwig();
        $controller = $this->controller(spaceAccessResolver: $resolver);
        WikiControllerContainerBuilder::bind($controller, new TestUser('user-1'), ['twig' => $twig]);

        $request = Request::create('/search?space=eng&q=deploy');
        $request->attributes->set(WikiSearchScopeListener::ATTRIBUTE, 'eng');
        $controller->search($request);
        $filters = $twig->context['page']->filters;
        self::assertInstanceOf(FormView::class, $filters);
        self::assertContains('hidden', $filters->children['space']->vars['block_prefixes']);
        self::assertSame('eng', $filters->children['space']->vars['value']);
    }

    public function testIndexPaginatesSpaces(): void
    {
        $spaces = [];
        for ($i = 1; $i <= 5; ++$i) {
            $spaces[] = new WikiSpace('space-' . $i, 'Space ' . $i, WikiSpaceOwnerScope::User, 'user-1');
        }

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn($spaces);

        $twig       = $this->capturingTwig();
        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pagination: ['spaces_per_page' => 2, 'revisions_per_page' => 25, 'max_tree_pages' => 500],
        );
        WikiControllerContainerBuilder::bind($controller, new TestUser(), ['twig' => $twig]);

        $controller->index(new Request(['page' => '2']));
        $page = $twig->context['page'];
        self::assertInstanceOf(ListPage::class, $page);
        self::assertNotNull($page->pagination);
        self::assertSame([2, 3, 5, 2], [$page->pagination->page, $page->pagination->totalPages, $page->pagination->total, $page->pagination->perPage]);
        self::assertSame(['space-3', 'space-4'], array_column($page->rows, 'slug'));

        $controller->index(new Request(['page' => '99']));
        self::assertSame(3, $twig->context['page']->pagination->page);
        self::assertSame(['space-5'], array_column($twig->context['page']->rows, 'slug'));

        $controller->index(new Request(['page' => '-4']));
        self::assertSame(1, $twig->context['page']->pagination->page);

        $controller->index();
        self::assertSame(1, $twig->context['page']->pagination->page);
    }

    public function testSpaceTreeIsCappedAndFlagged(): void
    {
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $pages = [];
        for ($i = 1; $i <= 11; ++$i) {
            $pages[] = new WikiPage($space, 'page-' . $i, 'Page ' . $i);
        }

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->expects(self::exactly(2))->method('findActiveBySpace')
            ->with($space, 11)
            ->willReturnOnConsecutiveCalls($pages, array_slice($pages, 0, 10));

        $twig       = $this->capturingTwig();
        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            pagination: ['spaces_per_page' => 24, 'revisions_per_page' => 25, 'max_tree_pages' => 10],
        );
        WikiControllerContainerBuilder::bind($controller, new TestUser(), ['twig' => $twig]);

        $controller->space('eng');
        self::assertTrue($twig->context['tree_truncated']);
        self::assertCount(10, $twig->context['tree']);
        self::assertSame(10, $twig->context['max_tree_pages']);

        $controller->space('eng');
        self::assertFalse($twig->context['tree_truncated']);
        self::assertCount(10, $twig->context['tree']);
    }

    public function testPageHistoryPaginatesRevisions(): void
    {
        $user      = new TestUser('user-1');
        $space     = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page      = new WikiPage($space, 'welcome', 'Welcome');
        $revisions = [];
        for ($i = 6; $i >= 1; --$i) {
            $revisions[] = new WikiPageRevision($page, $i, '<p>' . $i . '</p>', $user);
        }

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('findByPage')->willReturnCallback(
            static fn (WikiPage $p, ?int $limit, int $offset): array => array_slice($revisions, $offset, $limit),
        );

        $twig       = $this->capturingTwig();
        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            revisionRepository: $revisionRepo,
            pagination: ['spaces_per_page' => 24, 'revisions_per_page' => 2, 'max_tree_pages' => 500],
        );
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);

        $controller->pageHistory('eng', 'welcome', new Request(['page' => '2']));
        $history = $twig->context['page'];
        self::assertInstanceOf(ListPage::class, $history);
        self::assertSame([4, 3], array_column($history->rows, 'id'));
        // the last row compares with the first revision of the next page (v2)
        self::assertStringContainsString('nowo_wiki_page_diff', (string) $history->rowActions($history->rows[1])[0]->href);
        self::assertNotNull($history->pagination);
        self::assertSame([2, 2], [$history->pagination->page, $history->pagination->perPage]);
        self::assertGreaterThanOrEqual(3, $history->pagination->totalPages);

        $controller->pageHistory('eng', 'welcome', new Request(['page' => '3']));
        $history = $twig->context['page'];
        self::assertSame([2, 1], array_column($history->rows, 'id'));
        self::assertSame([], $history->rowActions($history->rows[1]));
        self::assertSame(3, $history->pagination?->totalPages);

        $controller->pageHistory('eng', 'welcome');
        self::assertSame(1, $twig->context['page']->pagination?->page);

        // 1.12: no pagination region when every revision fits on one page.
        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            revisionRepository: $revisionRepo,
            pagination: ['spaces_per_page' => 24, 'revisions_per_page' => 10, 'max_tree_pages' => 500],
        );
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->pageHistory('eng', 'welcome');
        self::assertCount(6, $twig->context['page']->rows);
        self::assertNull($twig->context['page']->pagination);
    }

    public function testTheHistoryTimelineAddsSaveVersionAndCopyToNewPage(): void
    {
        $user  = new TestUser();
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 'team-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $v1    = new WikiPageRevision($page, 1, '<p>1</p>', $user);
        $v2    = new WikiPageRevision($page, 2, '<p>2</p>', $user);
        $page->setCurrentRevision($v2);

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('findByPage')->willReturn([$v2, $v1]);
        $labels = $this->createStub(WikiRevisionLabelRepositoryInterface::class);
        $labels->method('labelsFor')->willReturn([$v1->getId() => 'Before']);
        $timeline = new WikiHistoryTimeline($labels, new WikiAuthorLabel('secret'));
        $this->routes += [
            'page_version_save' => ['path' => '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/versions/new', 'name' => 'nowo_wiki_page_version_save'],
            'page_version_copy' => ['path' => '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/revisions/{revisionNumber}/copy', 'name' => 'nowo_wiki_page_version_copy'],
        ];

        $twig       = $this->capturingTwig();
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, revisionRepository: $revisionRepo, timeline: $timeline);
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);

        $controller->pageHistory('eng', 'welcome');
        $history = $twig->context['page'];
        self::assertInstanceOf(ListPage::class, $history);
        self::assertSame(['', 'Before'], array_column($history->rows, 'label'));
        self::assertContains('wiki-version-copy', array_map(static fn (Action $a) => $a->attributes['data-testid'] ?? null, $history->rowActions($history->rows[0])));

        $controller->viewPage('eng', 'welcome');
        self::assertContains('wiki-save-version', array_map(static fn ($a) => $a->attributes['data-testid'] ?? null, $twig->context['page']->header->actions));

        // Without the right to create pages: no Copy to new page.
        $roles      = $this->createConfiguredMock(WikiAccessCheckerInterface::class, ['canAccess' => true, 'canList' => true, 'canCreate' => false, 'canEdit' => true, 'canViewHistory' => true, 'canArchive' => true, 'canAskAi' => true, 'canImport' => true, 'canExport' => true]);
        $controller = $this->controller(accessChecker: $roles, spaceAccessResolver: $resolver, pageRepository: $pageRepo, revisionRepository: $revisionRepo, timeline: $timeline);
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->pageHistory('eng', 'welcome');
        self::assertNotContains('wiki-version-copy', array_map(static fn ($a) => $a->attributes['data-testid'] ?? null, $twig->context['page']->rowActions($twig->context['page']->rows[0])));
    }

    public function testDenyWhenCannotList(): void
    {
        $checker = $this->createMock(WikiAccessCheckerInterface::class);
        $checker->method('canList')->willReturn(false);

        $controller = $this->controller(accessChecker: $checker);
        WikiControllerContainerBuilder::bind($controller, new TestUser());

        $this->expectException(AccessDeniedHttpException::class);
        $controller->index();
    }

    public function testViewPageRendersContent(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->viewPage('eng', 'welcome');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('page_view', (string) $response->getContent());
    }

    public function testViewPageRendersMarkdownForTheViewerWithRichContent(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>cache</p>', $user, 'source'));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $viewer = new class implements WikiMarkdownRendererInterface, WikiViewerMarkdownRendererInterface {
            public function render(string $markdown): string
            {
                return 'neutral';
            }

            public function renderForViewer(string $markdown): string
            {
                return '<p>for viewer: ' . $markdown . '</p>';
            }
        };

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, bodyRenderer: new WikiRevisionBodyRenderer($viewer, new WikiHtmlSanitizer()));
        $twig       = new class {
            /** @var array<string, mixed> */
            public array $context = [];

            /** @param array<string, mixed> $context */
            public function render(string $name, array $context = []): string
            {
                $this->context = $context;

                return $name;
            }
        };
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);

        $controller->viewPage('eng', 'welcome');

        self::assertSame('<p>for viewer: source</p>', $twig->context['content_html']);
        self::assertTrue($twig->context['rich_content']);

        $page->setCurrentRevision(null);
        $controller->viewPage('eng', 'welcome');
        self::assertSame('', $twig->context['content_html']);
    }

    public function testViewPageCarriesTheCommentsPanelAndTheReadOnlyMount(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user, 'Hi **there**'));
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $this->routes['attachment_upload'] = ['path' => '/up', 'name' => 'nowo_wiki_attachment_upload'];

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, editor: ['type' => 'milkdown', 'tiptap_config' => 'notion'], commentsPanel: $this->commentsPanel($space, [WikiAction::ViewComments, WikiAction::Comment]));
        $twig       = $this->capturingTwig();
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $response = $controller->viewPage('eng', 'welcome');

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(3, $twig->context['comments']['count']);
        self::assertSame('Hi **there**', $twig->context['comments_view']['markdown']);
        self::assertSame('container', $twig->context['comments_view']['options']['comments']['panel']);
        self::assertTrue($twig->context['comments_view']['options']['comments']['can_create']);
        self::assertArrayNotHasKey('collaboration', $twig->context['comments_view']['options']);
        self::assertArrayNotHasKey('upload_url', $twig->context['comments_view']['options']);
        // The tab row is always there (B-Q1).
        self::assertNotNull($twig->context['page']->header->tabs);

        // A page without a revision: the panel, no read-only mount.
        $page->setCurrentRevision(null);
        $controller->viewPage('eng', 'welcome');
        self::assertArrayHasKey('comments', $twig->context);
        self::assertArrayNotHasKey('comments_view', $twig->context);

        // 1.16 default: a commenter who may not edit gets the server-rendered threads, never the page source.
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user, 'Hi **there** <!-- hidden -->'));
        $reader     = $this->createConfiguredMock(WikiAccessCheckerInterface::class, ['canAccess' => true, 'canList' => true, 'canEdit' => false, 'canViewHistory' => true, 'canArchive' => false, 'canAskAi' => false, 'canImport' => false, 'canExport' => false, 'canCreate' => false]);
        $controller = $this->controller(accessChecker: $reader, spaceAccessResolver: $resolver, pageRepository: $pageRepo, editor: ['type' => 'milkdown', 'tiptap_config' => 'notion'], commentsPanel: $this->commentsPanel($space, [WikiAction::ViewComments, WikiAction::Comment]));
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $response = $controller->viewPage('eng', 'welcome');
        self::assertFalse($twig->context['comments']['mounted']);
        self::assertNull($twig->context['comments']['edit_href']);
        self::assertArrayNotHasKey('comments_view', $twig->context);
        self::assertArrayNotHasKey('copy_markdown', $twig->context);
        // Every response with the panel is private and never stored.
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));

        // comments.read_view_source opts every commenter in to the read-only mount (and the source).
        $controller = $this->controller(accessChecker: $reader, spaceAccessResolver: $resolver, pageRepository: $pageRepo, editor: ['type' => 'milkdown', 'tiptap_config' => 'notion'], commentsPanel: $this->commentsPanel($space, [WikiAction::ViewComments], true));
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->viewPage('eng', 'welcome');
        self::assertTrue($twig->context['comments']['mounted']);
        self::assertNull($twig->context['comments']['edit_href']);
        self::assertSame('Hi **there** <!-- hidden -->', $twig->context['comments_view']['markdown']);

        // Without ViewComments: no panel at all.
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, commentsPanel: $this->commentsPanel($space, [WikiAction::Comment]));
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->viewPage('eng', 'welcome');
        self::assertArrayNotHasKey('comments', $twig->context);
    }

    public function testEditPageMountsTheThreadComponentIntoThePanel(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user, 'Hi'));
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, editor: ['type' => 'markdown', 'tiptap_config' => 'notion'], commentsPanel: $this->commentsPanel($space, [WikiAction::ViewComments]));
        $twig       = $this->capturingTwig();
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $response = $controller->editPage(Request::create('/edit'), 'eng', 'welcome');

        self::assertSame(3, $twig->context['comments']['count']);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $tabs = $twig->context['page']->header->tabs;
        self::assertSame(['wiki.tabs.page', 'wiki.tabs.edit', 'wiki.tabs.history'], array_map(static fn ($item): string => $item->label->key, $tabs->items));
        self::assertTrue($tabs->items[1]->active);
    }

    public function testViewPageNotFoundForForeignSpace(): void
    {
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        WikiControllerContainerBuilder::bind($controller, new TestUser());

        $this->expectException(NotFoundHttpException::class);
        $controller->viewPage('eng', 'missing');
    }

    public function testArchiveRequiresValidCsrf(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $checker = $this->createMock(WikiAccessCheckerInterface::class);
        $checker->method('canArchive')->willReturn(true);

        $controller = $this->controller(accessChecker: $checker, spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $request = Request::create('/archive', 'POST', ['_token' => 'invalid']);

        $this->expectException(AccessDeniedHttpException::class);
        $controller->archivePage($request, 'eng', 'welcome');
    }

    /**
     * 1.33 (web_ui.edit_view.layout: read): the edit form gets the read view's layout variables (tree, its cap, the
     * search link, the rail with its fold state, the space icon), the same as the page view; the form layout (default)
     * none of them.
     */
    public function testTheEditFormTakesTheReadLayoutVariables(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user, 'Hi'));
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $pageRepo->method('findActiveBySpace')->willReturn([$page]);
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name): string => '/' . $name);
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('getToken')->willReturnCallback(static fn (string $id): CsrfToken => new CsrfToken($id, 'tok'));
        $stack = new RequestStack();
        $rail  = new WikiTreeRail(new SessionWikiPanelStateStore($stack), $router, $csrf, ['space_panel_state' => ['path' => '/s', 'name' => 'nowo_wiki_space_panel_state']]);
        $keys  = ['tree', 'tree_truncated', 'max_tree_pages', 'tree_search_href', 'tree_rail', 'space_icon'];

        // Default (form): none of the layout variables.
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, treeRail: $rail);
        $twig       = $this->capturingTwig();
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->editPage(Request::create('/edit'), 'eng', 'welcome');
        foreach ($keys as $key) {
            self::assertArrayNotHasKey($key, $twig->context, $key);
        }

        // Read: the page view's variables, the same values.
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, treeRail: $rail, layout: ['edit_layout' => 'read']);
        $container  = WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        /** @var RequestStack $requests */
        $requests = $container->get('request_stack');
        $stack->push($requests->getCurrentRequest() ?? Request::create('/'));
        $controller->editPage(Request::create('/edit'), 'eng', 'welcome');
        $edit = $twig->context;
        $controller->viewPage('eng', 'welcome');
        foreach ($keys as $key) {
            self::assertArrayHasKey($key, $edit, $key);
            self::assertEquals($twig->context[$key], $edit[$key], $key);
        }
        self::assertSame('Welcome', $edit['tree'][0]['title']);
        self::assertTrue($edit['tree'][0]['current']);
        self::assertSame(WikiTreeRail::ID, $edit['tree_rail']['id']);
        self::assertInstanceOf(FormView::class, $edit['page']->form);
    }

    /** 1.33: the form shown again after a lost save keeps the read layout. */
    public function testTheFormAgainKeepsTheReadLayout(): void
    {
        $revisions = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisions->method('getNextRevisionNumber')->willReturn(2);
        $revisions->method('save')->willThrowException(iterator_to_array(self::saveCollisions())['deadlock'][0]);
        [$controller, , , $twig, $post] = $this->collabEditPage(revisions: $revisions, layout: ['edit_layout' => 'read', 'path' => 'card']);

        self::assertSame(Response::HTTP_CONFLICT, $controller->editPage($post([]), 'eng', 'welcome')->getStatusCode());
        self::assertSame([], $twig->context['tree']);
        self::assertFalse($twig->context['tree_truncated']);
        self::assertSame(500, $twig->context['max_tree_pages']);
        self::assertSame(['Engineering'], array_column($twig->context['page_path'], 'label'));
        self::assertSame('Hi there', $twig->context['page']->form->children['content']->vars['value']);
    }

    /**
     * 1.29: the tree rail on the space home and the page view (web_ui.tree_rail), and the title dedupe of the read view
     * (web_ui.page_header.title: dedupe) in the server body and as a hint for the read-only editor.
     */
    public function testTheTreeRailAndTheTitleDedupe(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<h1>Welcome</h1><p>Hi</p>', $user, "# Welcome\n\nHi"));
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $pageRepo->method('findActiveBySpace')->willReturn([$page]);
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name): string => '/' . $name);
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('getToken')->willReturnCallback(static fn (string $id): CsrfToken => new CsrfToken($id, 'tok'));
        $stack = new RequestStack();
        $rail  = new WikiTreeRail(new SessionWikiPanelStateStore($stack), $router, $csrf, ['space_panel_state' => ['path' => '/s', 'name' => 'nowo_wiki_space_panel_state']]);

        // Defaults: no rail, the body as written.
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        $twig       = $this->capturingTwig();
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->viewPage('eng', 'welcome');
        self::assertArrayNotHasKey('tree_rail', $twig->context);
        self::assertSame('<h1>Welcome</h1><p>Hi</p>', $twig->context['content_html']);
        $controller->space('eng');
        self::assertArrayNotHasKey('tree_rail', $twig->context);

        // On: the rail on both views, the duplicate heading gone from the read view.
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, editor: ['type' => 'milkdown', 'tiptap_config' => 'notion'], commentsPanel: $this->commentsPanel($space, [WikiAction::ViewComments]), treeRail: $rail, layout: ['title' => 'dedupe']);
        $container  = WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        /** @var RequestStack $requests */
        $requests = $container->get('request_stack');
        $stack->push($requests->getCurrentRequest() ?? Request::create('/'));
        $controller->viewPage('eng', 'welcome');
        self::assertSame(WikiTreeRail::ID, $twig->context['tree_rail']['id']);
        self::assertFalse($twig->context['tree_rail']['collapsed']);
        self::assertSame('/nowo_wiki_space_panel_state', $twig->context['tree_rail']['state_url']);
        self::assertSame('<p>Hi</p>', $twig->context['content_html']);
        self::assertSame('Welcome', $twig->context['comments_view']['dedupe_title']);
        // 1.30: the body started with the title, so the read-only editor hides its heading from the first paint.
        self::assertTrue($twig->context['comments_view']['title_deduped']);
        $controller->space('eng');
        self::assertSame(WikiTreeRail::ID, $twig->context['tree_rail']['id']);

        // Without dedupe the read-only editor gets no hint.
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, editor: ['type' => 'milkdown', 'tiptap_config' => 'notion'], commentsPanel: $this->commentsPanel($space, [WikiAction::ViewComments]));
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->viewPage('eng', 'welcome');
        self::assertNull($twig->context['comments_view']['dedupe_title']);
        self::assertFalse($twig->context['comments_view']['title_deduped']);
        self::assertArrayNotHasKey('title_in_body', $twig->context);

        // 1.30 title: body — the body keeps its heading, the header is told to leave its title out; the read-only
        // editor gets no dedupe hint (it keeps the heading too).
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, editor: ['type' => 'milkdown', 'tiptap_config' => 'notion'], commentsPanel: $this->commentsPanel($space, [WikiAction::ViewComments]), layout: ['title' => 'body']);
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->viewPage('eng', 'welcome');
        self::assertTrue($twig->context['title_in_body']);
        self::assertSame('<h1>Welcome</h1><p>Hi</p>', $twig->context['content_html']);
        self::assertNull($twig->context['comments_view']['dedupe_title']);
        // No matching heading: the header is unchanged.
        $page->setCurrentRevision(new WikiPageRevision($page, 2, '<h1>Other</h1><p>Hi</p>', $user, "# Other\n\nHi"));
        $controller->viewPage('eng', 'welcome');
        self::assertArrayNotHasKey('title_in_body', $twig->context);
    }

    public function testSpaceRendersTree(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([$page]);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->space('eng');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('space', (string) $response->getContent());
    }

    public function testSearchWithoutSpaceSlug(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'deploy', 'Deploy');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            searchService: $this->createSearchService([[$page, 'contentHtml' => '<p>deploy runbook</p>']]),
        );
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->search(Request::create('/search?q=deploy'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('search', (string) $response->getContent());
    }

    public function testAskAiShowsUnavailableWhenNotConfigured(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->askAi(Request::create('/ask'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('ai_ask', (string) $response->getContent());
        // WK-L1: the page answer varies on the dialog header like the dialog fragment.
        self::assertContains('X-Nowo-Dialog', $response->getVary());
        $dialog = $controller->askAi(Request::create('/ask', 'GET', [], [], [], ['HTTP_X_NOWO_DIALOG' => '1']));
        self::assertContains('X-Nowo-Dialog', $dialog->getVary());
    }

    /**
     * 1.19.1: with nowo_wiki.ai.enabled false the extension drops the ai_ask route; the action answers 404 before
     * asking the access checker, the spaces or the assistant.
     */
    public function testAskAiIsNotFoundWhenTheAiIsDisabled(): void
    {
        unset($this->routes['ai_ask']);
        $assistant = $this->createMock(WikiAiAssistantInterface::class);
        $assistant->expects(self::never())->method('isAvailable');
        $assistant->expects(self::never())->method('ask');
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->expects(self::never())->method('listSpacesForUser');

        $controller = $this->controller(spaceAccessResolver: $resolver, aiAssistant: $assistant);
        WikiControllerContainerBuilder::bind($controller, new TestUser('user-1'));

        $this->expectException(NotFoundHttpException::class);
        $controller->askAi(Request::create('/ask', 'POST', ['q' => 'question']));
    }

    /**
     * 1.19.1: the index renders no Ask AI action nor dialog form when the AI is off (null assistant, no ai_ask
     * route), and none either when an assistant is available but the route is not registered.
     */
    public function testIndexRendersNoAiDialogWhenTheAiIsDisabled(): void
    {
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1')]);
        $available = $this->createConfiguredMock(WikiAiAssistantInterface::class, ['isAvailable' => true]);

        foreach ([[new NullWikiAiAssistant(), true], [$available, false]] as [$assistant, $keepRoute]) {
            if (!$keepRoute) {
                unset($this->routes['ai_ask']);
            }
            $twig       = $this->capturingTwig();
            $controller = $this->controller(spaceAccessResolver: $resolver, aiAssistant: $assistant);
            WikiControllerContainerBuilder::bind($controller, new TestUser(), ['twig' => $twig]);
            $controller->index();

            self::assertNull($twig->context['ai_form']);
            self::assertFalse($twig->context['ai_dialog']);
            self::assertInstanceOf(ListPage::class, $twig->context['page']);
            foreach ($twig->context['page']->header->actions as $action) {
                self::assertNotSame(WikiPageFactory::AI_DIALOG_ID, $action->dialogId);
            }
        }

        // Control: AI available and its route registered offer the dialog.
        $this->setUp();
        $twig       = $this->capturingTwig();
        $controller = $this->controller(spaceAccessResolver: $resolver, aiAssistant: $available);
        WikiControllerContainerBuilder::bind($controller, new TestUser(), ['twig' => $twig]);
        $controller->index();
        // 1.53 (lazy dialogs): the dialog, but no form in the page; the action links to the ask page.
        self::assertNull($twig->context['ai_form']);
        self::assertTrue($twig->context['ai_dialog']);
        $open = array_values(array_filter($twig->context['page']->header->actions, static fn ($action): bool => $action->dialogId === WikiPageFactory::AI_DIALOG_ID));
        self::assertCount(1, $open);
        self::assertSame('/generated/nowo_wiki_ai_ask', $open[0]->href);
        self::assertTrue($open[0]->attributes['data-nowo-ui-dialog-form']);
    }

    public function testPageHistoryRendersRevisions(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $rev   = new WikiPageRevision($page, 1, '<p>Hi</p>', $user);

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('findByPage')->willReturn([$rev]);

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            revisionRepository: $revisionRepo,
        );
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->pageHistory('eng', 'welcome');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('page_history', (string) $response->getContent());
        // 1.30 (web_ui.page_header.tabs: toolbar): the page tabs for the header buttons, History current; not by default.
        $twig = $this->capturingTwig();
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->pageHistory('eng', 'welcome');
        self::assertArrayNotHasKey('history_tabs', $twig->context);
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, revisionRepository: $revisionRepo, layout: ['tabs' => 'toolbar']);
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->pageHistory('eng', 'welcome');
        $tabs = $twig->context['history_tabs'];
        self::assertInstanceOf(AreaNav::class, $tabs);
        self::assertSame(['wiki-tab-page', 'wiki-tab-edit', 'wiki-tab-history'], array_map(static fn (AreaNavItem $item): mixed => $item->attributes['data-testid'] ?? null, $tabs->items));
        self::assertSame([false, false, true], array_map(static fn (AreaNavItem $item): bool => $item->active, $tabs->items));

        // A reader without Edit: no Edit button.
        $controller = $this->controller(accessChecker: $this->createConfiguredMock(WikiAccessCheckerInterface::class, ['canAccess' => true, 'canList' => true, 'canEdit' => false, 'canViewHistory' => true, 'canArchive' => false, 'canCreate' => false]), spaceAccessResolver: $resolver, pageRepository: $pageRepo, revisionRepository: $revisionRepo, layout: ['tabs' => 'toolbar']);
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->pageHistory('eng', 'welcome');
        self::assertSame(['wiki-tab-page', 'wiki-tab-history'], array_map(static fn (AreaNavItem $item): mixed => $item->attributes['data-testid'] ?? null, $twig->context['history_tabs']->items));
    }

    public function testPageDiffNotFoundWhenRevisionMissing(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $this->expectException(NotFoundHttpException::class);
        $controller->pageDiff(Request::create('/diff?from=1&to=2'), 'eng', 'welcome');
    }

    public function testPageDiffRendersWhenRevisionsExist(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $from  = new WikiPageRevision($page, 1, '<p>old</p>', $user);
        $to    = new WikiPageRevision($page, 2, '<p>new</p>', $user);

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('findByPageAndNumber')->willReturnMap([
            [$page, 1, $from],
            [$page, 2, $to],
        ]);

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            revisionRepository: $revisionRepo,
        );
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->pageDiff(Request::create('/diff?from=1&to=2'), 'eng', 'welcome');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('page_diff', (string) $response->getContent());
    }

    /** 1.45: favourites, recents and backlinks on the page view and the space home, for the viewer only. */
    public function testViewPageCarriesTheViewersQuickAccessAndBacklinks(): void
    {
        $em     = SqliteWikiEntityManager::create();
        $user   = new TestUser('user-1');
        $space  = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $ops    = new WikiSpace('ops', 'Operations', WikiSpaceOwnerScope::User, 'user-1');
        $page   = new WikiPage($space, 'welcome', 'Welcome');
        $other  = new WikiPage($space, 'other', 'Other');
        $linker = new WikiPage($ops, 'linker', 'Linker');
        $nearby = new WikiPage($space, 'nearby', 'Nearby');
        foreach ([$space, $ops, $page, $other, $linker, $nearby] as $entity) {
            $em->persist($entity);
        }
        foreach ([$page, $other, $nearby] as $item) {
            $revision = new WikiPageRevision($item, 1, '<p>Hi</p>', null);
            $em->persist($revision);
            $item->setCurrentRevision($revision);
        }
        $em->persist(new WikiPageReference($linker, $page->getId()));
        $em->persist(new WikiPageReference($nearby, $page->getId()));
        $em->flush();
        $resolver = $this->createStub(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space, $ops]);
        $runner  = new WikiTransactionRunner($em, backoffBaseMilliseconds: 0);
        $checker = CallbackSpaceAccessChecker::allowing(...WikiAction::cases());
        $roles   = $this->createConfiguredStub(WikiAccessCheckerInterface::class, ['canAccess' => true, 'canList' => true, 'canEdit' => true, 'canViewHistory' => true, 'canArchive' => false, 'canCreate' => false]);
        $spaces  = new WikiReadableSpaces($roles, $resolver, $checker, new WikiTenantPathsLinkTenantResolver());
        $router  = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name): string => '/generated/' . $name);
        $quick = new WikiQuickAccess(new WikiQuickAccessStore($runner), ['enabled' => true, 'max' => 10, 'shown' => 5], ['enabled' => true, 'keep' => 10, 'shown' => 5, 'retention_days' => 90], urls: new WikiImportUrls($router, $this->routes));
        $quick->setFavourite($spaces->forView($user, $space), $other, true);
        $this->routes['page_favourite'] = ['path' => '/fav', 'name' => 'nowo_wiki_page_favourite'];
        $twig                           = $this->capturingTwig();
        $controller                     = $this->controller(accessChecker: $roles, spaceAccessResolver: $resolver, pageRepository: new DoctrineOrmWikiPageRepository($em), quickAccess: $quick, backlinks: new WikiBacklinks($runner), readableSpaces: $spaces);
        $container                      = WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);

        // A HEAD request and a prefetch are not visits.
        $stack = $container->get('request_stack');
        $head  = Request::create('/x', 'HEAD');
        $head->setSession($stack->getMainRequest()->getSession());
        $stack->push($head);
        $controller->viewPage('eng', 'nearby');
        $stack->pop();
        $prefetch = Request::create('/x');
        $prefetch->headers->set('Sec-Purpose', 'prefetch;prerender');
        $prefetch->setSession($stack->getMainRequest()->getSession());
        $stack->push($prefetch);
        $controller->viewPage('eng', 'nearby');
        $stack->pop();
        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_page_visits'));
        $controller->viewPage('eng', 'other');
        $response = $controller->viewPage('eng', 'welcome');

        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $quickVars = $twig->context['quick_access'];
        self::assertSame(['Other'], array_column($quickVars['favourites'], 'title'));
        self::assertSame(['Other'], array_column($quickVars['recents'], 'title'), 'the current page is not a recent');
        self::assertFalse($quickVars['favourites'][0]['current']);
        self::assertSame('/generated/nowo_wiki_page_view', $quickVars['favourites'][0]['href']);
        self::assertSame(['Linker', 'Nearby'], array_column($twig->context['backlinks'], 'title'));
        self::assertSame(['Operations', null], array_column($twig->context['backlinks'], 'space'));
        $favourite = array_values(array_filter($twig->context['page']->header->actions, static fn (Action $action): bool => ($action->attributes['data-testid'] ?? null) === 'wiki-favourite'));
        self::assertCount(1, $favourite);
        self::assertSame('off', $favourite[0]->attributes['data-wiki-favourite']);
        self::assertSame('1', $favourite[0]->form?->children['favourite']->vars['value']);

        $controller->viewPage('eng', 'other');
        $favourite = array_values(array_filter($twig->context['page']->header->actions, static fn (Action $action): bool => ($action->attributes['data-testid'] ?? null) === 'wiki-favourite'));
        self::assertSame('on', $favourite[0]->attributes['data-wiki-favourite']);
        self::assertTrue($twig->context['quick_access']['favourites'][0]['current']);

        // The space home lists both sections too (no current page).
        $response = $controller->space('eng');
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $recents = array_column($twig->context['quick_access']['recents'], 'title');
        sort($recents);
        self::assertSame(['Other', 'Welcome'], $recents, 'both visits (same second: any order)');

        // Without the favourite route, or for a user without an id, no toggle.
        unset($this->routes['page_favourite']);
        $controller = $this->controller(accessChecker: $roles, spaceAccessResolver: $resolver, pageRepository: new DoctrineOrmWikiPageRepository($em), quickAccess: $quick, readableSpaces: $spaces);
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->viewPage('eng', 'welcome');
        self::assertSame([], array_filter($twig->context['page']->header->actions, static fn (Action $action): bool => ($action->attributes['data-testid'] ?? null) === 'wiki-favourite'));
        self::assertArrayNotHasKey('backlinks', $twig->context);
        unset($this->routes['page_view']);
        $controller = $this->controller(accessChecker: $roles, spaceAccessResolver: $resolver, pageRepository: new DoctrineOrmWikiPageRepository($em), quickAccess: $quick, readableSpaces: $spaces);
        self::assertNull((fn (): ?array => $this->quickAccessVars($spaces->forView($user, $space), null))->call($controller));
        self::assertNull((fn (): ?array => $this->quickAccessVars(null, null))->call($controller));
        self::assertFalse((fn (): bool => self::isPrefetch(null))->call($controller));
    }

    /** 1.45 (history.rendered_diff): two Markdown revisions get the rendered diff; an HTML one keeps the line diff. */
    public function testPageDiffUsesTheRenderedDiffForMarkdownRevisions(): void
    {
        $user     = new TestUser('user-1');
        $space    = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page     = new WikiPage($space, 'welcome', 'Welcome');
        $html     = new WikiPageRevision($page, 1, '<p>old</p>', $user);
        $from     = new WikiPageRevision($page, 2, '', $user, 'The quick fox.');
        $to       = new WikiPageRevision($page, 3, '', $user, 'The slow fox.');
        $resolver = $this->createStub(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createStub(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $revisionRepo = $this->createStub(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('findByPageAndNumber')->willReturnMap([[$page, 1, $html], [$page, 2, $from], [$page, 3, $to]]);
        $rendered = new WikiRenderedRevisionDiff(new MilkdownWikiMarkdownRenderer([], new NullPageResolver(), new NullUserResolver(), new AllowlistIconResolver()), new WikiHtmlSanitizer());
        $twig     = $this->capturingTwig();

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, revisionRepository: $revisionRepo, renderedDiff: $rendered);
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $controller->pageDiff(Request::create('/diff?from=2&to=3'), 'eng', 'welcome');
        self::assertSame([], $twig->context['diff']);
        self::assertSame(1, $twig->context['rendered_diff']['changes']);
        self::assertFalse($twig->context['rendered_diff']['fallback']);
        self::assertStringContainsString('<ins class="nowo-md-diff-ins"><span class="nowo-md-diff-sr">Inserted: </span>slow</ins>', $twig->context['rendered_diff']['html']);

        $controller->pageDiff(Request::create('/diff?from=1&to=3'), 'eng', 'welcome');
        self::assertNull($twig->context['rendered_diff']);
        self::assertNotSame([], $twig->context['diff']);
    }

    public function testEditPageGetRendersForm(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->editPage(Request::create('/edit'), 'eng', 'welcome');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('page_edit', (string) $response->getContent());
    }

    public function testEditPagePassesTheCollaborationOptionAndMarksTheSave(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user, 'Hi'));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $this->routes['page_collab'] = ['path' => '/collab/{action}', 'name' => 'nowo_wiki_page_collab'];
        $collab                      = new WikiCollabService(new InMemoryCollabStateStore(), $this->createStub(WikiCollabPublisherInterface::class), $this->createStub(WikiCollabSubscriberAuthorizerInterface::class), secret: 'test-secret');

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, editor: ['type' => 'markdown', 'tiptap_config' => 'notion'], collab: $collab);
        WikiControllerContainerBuilder::bind($controller, $user);

        self::assertSame(Response::HTTP_OK, $controller->editPage(Request::create('/edit'), 'eng', 'welcome')->getStatusCode());
    }

    public function testAFormSaveFromTheLiveSessionIsMarked(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user, 'Hi'));
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $collab = new WikiCollabService(new InMemoryCollabStateStore(), $this->createStub(WikiCollabPublisherInterface::class), $this->createStub(WikiCollabSubscriberAuthorizerInterface::class), secret: 'test-secret');

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, editor: ['type' => 'markdown', 'tiptap_config' => 'notion'], collab: $collab);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);
        $post       = static fn (string $session): Request => Request::create('/edit', 'POST', [
            'wiki_page_form'                 => ['title' => 'Welcome', 'content' => 'Hi there', '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_edit_' . $page->getId())],
            WikiCollabService::SESSION_FIELD => $session,
        ]);

        $inSession = $post($collab->topic($page));
        $controller->editPage($inSession, 'eng', 'welcome');
        self::assertSame($page->getId(), $inSession->attributes->get(WikiCollabService::SESSION_SAVE_ATTRIBUTE));

        $outside = $post('urn:other');
        $controller->editPage($outside, 'eng', 'welcome');
        self::assertFalse($outside->attributes->has(WikiCollabService::SESSION_SAVE_ATTRIBUTE));
    }

    /**
     * Audit HF-M1: a save outside the session while the log holds unsaved updates writes nothing and drops nothing.
     */
    public function testASaveOutsideTheSessionOverUnsavedUpdatesIsAConflict(): void
    {
        [$controller, $page, $store, $twig, $post, $publisher] = $this->collabEditPage();
        $store->append($page->getId(), 'dQ==');
        $publisher->expects(self::never())->method('publish');

        $response = $controller->editPage($post([]), 'eng', 'welcome');

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('Hi there', $twig->context['page']->form->children['content']->vars['value'], 'The text stays in the form.');
        self::assertSame(WikiCollabService::REPLACE_FIELD, $twig->context['collab_conflict']['replace_name']);
        self::assertSame($twig->context['collab_conflict']['form_id'], $twig->context['page']->formAttributes['id']);
        self::assertFalse($store->info($page->getId())->isEmpty(), 'The log stays.');
        self::assertSame(1, $page->getCurrentRevision()?->getRevisionNumber(), 'Nothing is saved.');
    }

    /** Audit HO-L2: the reason reaches any layout, also under a host template that prints no banner. */
    public function testAConflictAddsAFlashWithTheReason(): void
    {
        [$controller, $page, $store, , $post, , , $container] = $this->collabEditPage();
        $store->append($page->getId(), 'dQ==');

        $controller->editPage($post([]), 'eng', 'welcome');

        $this->assertTranslatable($this->flashes($container, 'warning')[0], 'wiki.collab.conflict_title');
    }

    /** Audit HO-L3: a restore over unsaved updates asks first, on a page of its own, and writes nothing until confirmed. */
    public function testARestoreOverUnsavedUpdatesAsksFirst(): void
    {
        [$controller, $page, $store, $twig, , , , $container] = $this->collabEditPage();
        $store->append($page->getId(), 'dQ==');
        $token = WikiControllerContainerBuilder::csrfToken($container, 'wiki_restore_' . $page->getId());

        $response = $controller->restoreRevision(Request::create('/r', 'POST', ['_token' => $token]), 'eng', 'welcome', 1);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertArrayHasKey(WikiCollabService::REPLACE_FIELD, $twig->context['page']->form->children);
        self::assertFalse($store->info($page->getId())->isEmpty(), 'The log stays.');
        self::assertSame(1, $page->getCurrentRevision()?->getRevisionNumber());

        $confirmed = $controller->restoreRevision(Request::create('/r', 'POST', ['_token' => $token, WikiCollabService::REPLACE_FIELD => '1']), 'eng', 'welcome', 1);
        self::assertSame(Response::HTTP_FOUND, $confirmed->getStatusCode());
    }

    /**
     * Audit HO-L4: the loser of two saves gets the form back with the text and a message, on either exception.
     *
     * @return iterable<string, array{Throwable}>
     */
    public static function saveCollisions(): iterable
    {
        $driver = new class('collision') extends RuntimeException implements DriverException {
            public function getSQLState(): ?string
            {
                return null;
            }
        };

        yield 'deadlock' => [new DeadlockException($driver, null)];
        yield 'duplicate revision number' => [new UniqueConstraintViolationException($driver, null)];
    }

    #[DataProvider('saveCollisions')]
    public function testLosingARaceKeepsTheTextAndSaysSo(Throwable $collision): void
    {
        $revisions = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisions->method('getNextRevisionNumber')->willReturn(2);
        $revisions->method('save')->willThrowException($collision);
        [$controller, , , $twig, $post, , , $container] = $this->collabEditPage(revisions: $revisions);

        $response = $controller->editPage($post([]), 'eng', 'welcome');

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame('Hi there', $twig->context['page']->form->children['content']->vars['value']);
        self::assertNull($twig->context['collab_conflict'], 'No "Replace for everyone": nobody has unsaved updates.');
        $this->assertTranslatable($this->flashes($container, 'error')[0], 'wiki.page.error.save_collision');
    }

    #[DataProvider('saveCollisions')]
    public function testLosingARaceOnARestoreSaysSo(Throwable $collision): void
    {
        $revisions = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisions->method('getNextRevisionNumber')->willReturn(2);
        $revisions->method('save')->willThrowException($collision);
        [$controller, $page, , , , , , $container] = $this->collabEditPage(revisions: $revisions);
        $revisions->method('findByPageAndNumber')->willReturn($page->getCurrentRevision());
        $token = WikiControllerContainerBuilder::csrfToken($container, 'wiki_restore_' . $page->getId());

        self::assertSame(Response::HTTP_FOUND, $controller->restoreRevision(Request::create('/r', 'POST', ['_token' => $token]), 'eng', 'welcome', 1)->getStatusCode());
        $this->assertTranslatable($this->flashes($container, 'error')[0], 'wiki.page.error.restore_collision');
    }

    /**
     * Audit HO-L5: a host listener that throws one of these after the revision is written must not say "Not saved".
     *
     * @return iterable<string, array{bool, string}>
     */
    public static function savesWrittenBeforeTheListener(): iterable
    {
        yield 'co-editing off' => [false, 'none'];
        yield 'Replace for everyone' => [true, 'replace'];
        yield 'session save' => [true, 'session'];
    }

    #[DataProvider('savesWrittenBeforeTheListener')]
    public function testAListenerFailureAfterTheWriteIsNotCalledALostRace(bool $collaboration, string $path): void
    {
        $driver = new class('from a listener') extends RuntimeException implements DriverException {
            public function getSQLState(): ?string
            {
                return null;
            }
        };
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WikiEvents::PAGE_SAVED, static function () use ($driver): never {
            throw new UniqueConstraintViolationException($driver, null);
        });
        [$controller, $page, , , $post, , $collab, $container] = $this->collabEditPage(collaboration: $collaboration, dispatcher: $dispatcher);
        $fields                                                = match ($path) {
            'replace' => [WikiCollabService::REPLACE_FIELD => '1'],
            'session' => [WikiCollabService::SESSION_FIELD => $collab->topic($page)],
            default   => [],
        };

        try {
            $controller->editPage($post($fields), 'eng', 'welcome');
            self::fail('The listener error must reach the kernel, as a 500.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame([], $this->flashes($container, 'error'));
        }
    }

    public function testARestoreWithNothingUnsavedDoesNotAsk(): void
    {
        [$controller, $page, , , , , , $container] = $this->collabEditPage();
        $token                                     = WikiControllerContainerBuilder::csrfToken($container, 'wiki_restore_' . $page->getId());

        self::assertSame(Response::HTTP_FOUND, $controller->restoreRevision(Request::create('/r', 'POST', ['_token' => $token]), 'eng', 'welcome', 1)->getStatusCode());
    }

    public function testReplaceForEveryoneSavesAndDropsTheLog(): void
    {
        [$controller, $page, $store, , $post] = $this->collabEditPage();
        $store->append($page->getId(), 'dQ==');

        self::assertSame(Response::HTTP_FOUND, $controller->editPage($post([WikiCollabService::REPLACE_FIELD => '1']), 'eng', 'welcome')->getStatusCode());
    }

    /**
     * @return iterable<string, array{callable(InMemoryCollabStateStore, string): void, array<string, string>}>
     */
    public static function savesWithoutConflict(): iterable
    {
        yield 'no log' => [static function (): void {}, []];
        yield 'empty log, seed claimed' => [static function (InMemoryCollabStateStore $store, string $id): void {
            $store->claimSeed($id, new DateTimeImmutable('-1 hour'), 'someone');
        }, []];
        yield 'updates a session save took in' => [static function (InMemoryCollabStateStore $store, string $id): void {
            $store->append($id, 'dQ==');
            $store->markSaved($id, 'rev-2');
        }, []];
    }

    /**
     * @param callable(InMemoryCollabStateStore, string): void $arrange
     * @param array<string, string> $fields
     */
    #[DataProvider('savesWithoutConflict')]
    public function testASaveOutsideTheSessionWithNothingUnsavedGoesThrough(callable $arrange, array $fields): void
    {
        [$controller, $page, $store, , $post] = $this->collabEditPage();
        $arrange($store, $page->getId());

        self::assertSame(Response::HTTP_FOUND, $controller->editPage($post($fields), 'eng', 'welcome')->getStatusCode());
    }

    public function testASaveFromTheSessionIsNeverAConflict(): void
    {
        [$controller, $page, $store, , $post, , $collab] = $this->collabEditPage();
        $store->append($page->getId(), 'dQ==');

        $request = $post([WikiCollabService::SESSION_FIELD => $collab->topic($page)]);
        self::assertSame(Response::HTTP_FOUND, $controller->editPage($request, 'eng', 'welcome')->getStatusCode());
        self::assertSame($page->getId(), $request->attributes->get(WikiCollabService::SESSION_SAVE_ATTRIBUTE));
    }

    public function testTheOptOutSavesAsBefore(): void
    {
        [$controller, $page, $store, , $post] = $this->collabEditPage(['save_conflict' => false]);
        $store->append($page->getId(), 'dQ==');

        self::assertSame(Response::HTTP_FOUND, $controller->editPage($post([]), 'eng', 'welcome')->getStatusCode());
    }

    public function testWithoutCollaborationThereIsNoConflict(): void
    {
        [$controller, , , , $post] = $this->collabEditPage(collaboration: false);

        self::assertSame(Response::HTTP_FOUND, $controller->editPage($post([]), 'eng', 'welcome')->getStatusCode());
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $layout 1.33: the controller's `web_ui` layout options
     *
     * @return array{WikiManageController, WikiPage, InMemoryCollabStateStore, object, callable(array<string, string>): Request, MockObject&WikiCollabPublisherInterface, WikiCollabService, Container}
     */
    private function collabEditPage(array $options = [], bool $collaboration = true, ?WikiPageRevisionRepositoryInterface $revisions = null, ?EventDispatcher $dispatcher = null, ?InMemoryCollabStateStore $store = null, array $layout = []): array
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user, 'Hi'));
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $store ??= new InMemoryCollabStateStore();
        $publisher                    = $this->createMock(WikiCollabPublisherInterface::class);
        $collab                       = new WikiCollabService($store, $publisher, $this->createStub(WikiCollabSubscriberAuthorizerInterface::class), $options, secret: 'test-secret');
        $this->routes['page_collab']  = ['path' => '/collab/{action}', 'name' => 'nowo_wiki_page_collab'];
        $this->routes['page_restore'] = ['path' => '/restore', 'name' => 'nowo_wiki_page_restore'];
        $twig                         = $this->capturingTwig();

        if (!$revisions instanceof WikiPageRevisionRepositoryInterface) {
            $revisions = $this->createMock(WikiPageRevisionRepositoryInterface::class);
            $revisions->method('findByPageAndNumber')->willReturn($page->getCurrentRevision());
            $revisions->method('getNextRevisionNumber')->willReturn(2);
        }

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, revisionRepository: $revisions, pageService: $dispatcher instanceof EventDispatcher ? new WikiPageService($pageRepo, $revisions, new WikiSlugger(), new WikiHtmlSanitizer(), $dispatcher) : null, editor: ['type' => 'markdown', 'tiptap_config' => 'notion'], collab: $collaboration ? $collab : null, layout: $layout);
        $container  = WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);
        $post       = static fn (array $fields): Request => Request::create('/edit', 'POST', [
            'wiki_page_form' => ['title' => 'Welcome', 'content' => 'Hi there', '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_edit_' . $page->getId())],
        ] + $fields);

        return [$controller, $page, $store, $twig, $post, $publisher, $collab, $container];
    }

    /**
     * Audit HO-L1 window 2: only digits count; anything else keeps today's behaviour.
     *
     * @return iterable<string, array{mixed, int|null}>
     */
    public static function sessionNumbers(): iterable
    {
        yield 'digits' => ['42', 42];
        yield 'zero' => ['0', 0];
        yield 'missing' => [null, null];
        yield 'empty' => ['', null];
        yield 'negative' => ['-1', null];
        yield 'letters' => ['12a', null];
        yield 'exponent' => ['1e3', null];
        yield 'space' => [' 42', null];
        yield 'too long' => ['1234567890123456789', null];
        yield 'array' => [['42'], null];
    }

    #[DataProvider('sessionNumbers')]
    public function testASessionSaveReadsTheNumberOnlyWhenItIsDigits(mixed $value, ?int $expected): void
    {
        [$controller, $page, , , $post, , $collab] = $this->collabEditPage();
        $request                                   = $post([WikiCollabService::SESSION_FIELD => $collab->topic($page)] + ($value !== null ? [WikiCollabService::SESSION_SEQ_FIELD => $value] : []));

        self::assertSame(Response::HTTP_FOUND, $controller->editPage($request, 'eng', 'welcome')->getStatusCode());

        self::assertSame($expected, $request->attributes->get(WikiCollabService::SESSION_SEQ_ATTRIBUTE));
    }

    public function testASaveOutsideTheSessionIgnoresTheNumber(): void
    {
        [$controller, , , , $post] = $this->collabEditPage();
        $request                   = $post([WikiCollabService::SESSION_SEQ_FIELD => '42']);

        $controller->editPage($request, 'eng', 'welcome');

        self::assertFalse($request->attributes->has(WikiCollabService::SESSION_SEQ_ATTRIBUTE));
    }

    /** Audit HV-M1: text from a replaced log asks, in or out of the session, even with nothing unsaved on the new log. */
    public function testASaveFromAReplacedLogAsks(): void
    {
        [$controller, $page, $store, $twig, $post, , $collab, $container] = $this->collabEditPage(store: new EpochInMemoryCollabStateStore());
        self::assertInstanceOf(EpochInMemoryCollabStateStore::class, $store);
        $old = $store->epoch($page->getId());
        $store->reset($page->getId(), 'rev');
        $e = [WikiCollabService::SESSION_EPOCH_FIELD => $old];

        foreach ([$e, $e + [WikiCollabService::SESSION_FIELD => $collab->topic($page)]] as $fields) {
            self::assertSame(Response::HTTP_CONFLICT, $controller->editPage($post($fields), 'eng', 'welcome')->getStatusCode());
            self::assertTrue($twig->context['collab_conflict']['replaced']);
        }
        self::assertSame(1, $page->getCurrentRevision()?->getRevisionNumber());
        $this->assertTranslatable($this->flashes($container, 'warning')[0], 'wiki.collab.conflict_title');
    }

    /** The conflict form carries the name in its action, so a second Save asks again: read from the query string too. */
    public function testTheNameInTheFormsActionCounts(): void
    {
        [$controller, $page, $store, , $post] = $this->collabEditPage(store: new EpochInMemoryCollabStateStore());
        self::assertInstanceOf(EpochInMemoryCollabStateStore::class, $store);
        $old = $store->epoch($page->getId());
        $store->reset($page->getId(), 'rev');
        $request = $post([]);
        $request->query->set(WikiCollabService::SESSION_EPOCH_FIELD, $old);

        self::assertSame(Response::HTTP_CONFLICT, $controller->editPage($request, 'eng', 'welcome')->getStatusCode());
    }

    public function testASaveOnTheCurrentLogGoesThrough(): void
    {
        [$controller, $page, $store, , $post, , $collab] = $this->collabEditPage(store: new EpochInMemoryCollabStateStore());
        self::assertInstanceOf(EpochInMemoryCollabStateStore::class, $store);
        $e = [WikiCollabService::SESSION_EPOCH_FIELD => $store->epoch($page->getId())];

        self::assertSame(Response::HTTP_FOUND, $controller->editPage($post($e + [WikiCollabService::SESSION_FIELD => $collab->topic($page)]), 'eng', 'welcome')->getStatusCode());
        self::assertSame(Response::HTTP_FOUND, $controller->editPage($post($e), 'eng', 'welcome')->getStatusCode());
    }

    /** A session save naming its log is written under the lock its name was compared under, or a Replace could land between. */
    public function testASessionSaveInItsLogWritesUnderTheLock(): void
    {
        $store     = new EpochInMemoryCollabStateStore();
        $lockedAt  = [];
        $revisions = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisions->method('getNextRevisionNumber')->willReturn(2);
        $revisions->method('save')->willReturnCallback(static function () use ($store, &$lockedAt): void {
            $lockedAt[] = $store->locked;
        });
        [$controller, $page, , , $post, , $collab] = $this->collabEditPage(revisions: $revisions, store: $store);
        $e                                         = [WikiCollabService::SESSION_EPOCH_FIELD => $store->epoch($page->getId())];

        $controller->editPage($post($e + [WikiCollabService::SESSION_FIELD => $collab->topic($page)]), 'eng', 'welcome');

        self::assertSame([true], $lockedAt);
    }

    public function testAMalformedNameOnTheFormIsIgnored(): void
    {
        [$controller, $page, $store, , $post] = $this->collabEditPage(store: new EpochInMemoryCollabStateStore());
        self::assertInstanceOf(EpochInMemoryCollabStateStore::class, $store);
        $store->reset($page->getId(), 'rev');

        self::assertSame(Response::HTTP_FOUND, $controller->editPage($post([WikiCollabService::SESSION_EPOCH_FIELD => 'not valid!']), 'eng', 'welcome')->getStatusCode());
    }

    /** A confirmed Replace from a replaced log is what the person chose, and it runs under the lock. */
    public function testReplaceFromAReplacedLogSaves(): void
    {
        [$controller, $page, $store, , $post] = $this->collabEditPage(store: new EpochInMemoryCollabStateStore());
        self::assertInstanceOf(EpochInMemoryCollabStateStore::class, $store);
        $old = $store->epoch($page->getId());
        $store->reset($page->getId(), 'rev');
        $current = $store->currentEpoch($page->getId());

        self::assertSame(Response::HTTP_FOUND, $controller->editPage($post([WikiCollabService::SESSION_EPOCH_FIELD => $old, WikiCollabService::REPLACE_FIELD => '1']), 'eng', 'welcome')->getStatusCode());
        self::assertNotSame($current, $store->currentEpoch($page->getId()), 'The replacement starts another log.');
    }

    public function testDenyWhenCannotEdit(): void
    {
        $checker = $this->createMock(WikiAccessCheckerInterface::class);
        $checker->method('canEdit')->willReturn(false);

        $controller = $this->controller(accessChecker: $checker);
        WikiControllerContainerBuilder::bind($controller, new TestUser());

        $this->expectException(AccessDeniedHttpException::class);
        $controller->editPage(Request::create('/edit'), 'eng', 'welcome');
    }

    public function testDenyWhenCannotViewHistory(): void
    {
        $checker = $this->createMock(WikiAccessCheckerInterface::class);
        $checker->method('canList')->willReturn(true);
        $checker->method('canViewHistory')->willReturn(false);

        $controller = $this->controller(accessChecker: $checker);
        WikiControllerContainerBuilder::bind($controller, new TestUser());

        $this->expectException(AccessDeniedHttpException::class);
        $controller->pageHistory('eng', 'welcome');
    }

    public function testViewArchivedPageNotFound(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->archive();

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $this->expectException(NotFoundHttpException::class);
        $controller->viewPage('eng', 'welcome');
    }

    public function testArchiveWithValidCsrfRedirects(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $pageRepo->expects(self::once())->method('save');

        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            revisionRepository: $revisionRepo,
        );
        $container = WikiControllerContainerBuilder::bind($controller, $user);

        $tokenId = 'wiki_archive_' . $page->getId();
        $request = Request::create('/archive', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, $tokenId),
        ]);

        $response = $controller->archivePage($request, 'eng', 'welcome');

        self::assertTrue($response->isRedirect());
    }

    public function testRequireUserDeniedWhenNotAuthenticated(): void
    {
        $controller = $this->controller();
        WikiControllerContainerBuilder::bind($controller);

        $this->expectException(AccessDeniedHttpException::class);
        $controller->index();
    }

    public function testEditPagePostSavesRevisionAndRedirects(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $pageRepo->expects(self::atLeastOnce())->method('save');

        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('getNextRevisionNumber')->willReturn(2);
        $revisionRepo->expects(self::once())->method('save');

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            revisionRepository: $revisionRepo,
        );
        $container = WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->editPage(
            $this->createWikiPageFormRequest($container, 'wiki_edit_' . $page->getId(), [
                'title'   => 'Updated',
                'content' => '<p>Updated</p>',
            ]),
            'eng',
            'welcome',
        );

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_page_view'));
    }

    /**
     * @return iterable<string, array{WikiPageRevision|null, string, string}>
     */
    public static function editorBodies(): iterable
    {
        $user = new TestUser('user-1');
        $page = new WikiPage(new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1'), 'welcome', 'Welcome');

        yield 'html revision in the markdown editor' => [new WikiPageRevision($page, 1, '<h2>Hi</h2><p><s>old</s></p>', $user), 'markdown', "## Hi\n\n~~old~~"];
        yield 'markdown revision in the markdown editor' => [new WikiPageRevision($page, 1, '<p>cache</p>', $user, '*source*'), 'markdown', '*source*'];
        yield 'markdown revision in the tiptap editor' => [new WikiPageRevision($page, 1, '<p><em>source</em></p>', $user, '*source*'), 'tiptap', '<p><em>source</em></p>'];
        yield 'page without revision' => [null, 'markdown', ''];
    }

    #[DataProvider('editorBodies')]
    public function testEditFormShowsTheBodyOfTheConfiguredEditor(?WikiPageRevision $revision, string $editorType, string $expected): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        if ($revision instanceof WikiPageRevision) {
            $page->setCurrentRevision($revision);
        }

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $twig       = $this->capturingTwig();
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, editor: ['type' => $editorType, 'tiptap_config' => 'notion', 'markdown_form_type' => null]);
        WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);

        $controller->editPage(Request::create('/edit'), 'eng', 'welcome');

        $form = $twig->context['page'];
        self::assertInstanceOf(FormPage::class, $form);
        self::assertNotNull($form->form);
        self::assertSame($expected, $form->form->children['content']->vars['value']);
    }

    public function testMarkdownEditorSavesAndCreatesMarkdownRevisions(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);
        $pageRepo->method('countBySpaceAndSlug')->willReturn(0);

        $saved        = [];
        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('getNextRevisionNumber')->willReturn(2);
        $revisionRepo->method('save')->willReturnCallback(static function (WikiPageRevision $revision) use (&$saved): void {
            $saved[] = $revision;
        });

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            revisionRepository: $revisionRepo,
            editor: ['type' => 'markdown', 'tiptap_config' => 'notion', 'markdown_form_type' => null],
        );
        $container = WikiControllerContainerBuilder::bind($controller, $user);

        $controller->editPage($this->createWikiPageFormRequest($container, 'wiki_edit_' . $page->getId(), ['content' => "| A |\r\n|---|\r\n| 1 |"]), 'eng', 'welcome');
        $controller->newPage($this->createWikiPageFormRequest($container, 'wiki_new_' . $space->getId(), ['title' => 'Fresh', 'content' => '- [x] done']), 'eng');

        self::assertCount(2, $saved);
        self::assertSame("| A |\n|---|\n| 1 |", $saved[0]->getContentMarkdown());
        self::assertStringContainsString('<td>1</td>', $saved[0]->getContentHtml());
        self::assertTrue($saved[1]->isMarkdown());
        self::assertSame('fresh', $saved[1]->getPage()->getSlug());
    }

    public function testNewPageGetRendersCreateForm(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->newPage(Request::create('/new'), 'eng');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('page_edit', (string) $response->getContent());
    }

    public function testNewPagePostCreatesPageAndRedirects(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('countBySpaceAndSlug')->willReturn(0);
        $pageRepo->expects(self::exactly(2))->method('save');

        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('getNextRevisionNumber')->willReturn(1);
        $revisionRepo->expects(self::once())->method('save');

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            revisionRepository: $revisionRepo,
        );
        $container = WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->newPage(
            $this->createWikiPageFormRequest($container, 'wiki_new_' . $space->getId(), [
                'title'   => 'New doc',
                'content' => '<p>Body</p>',
            ]),
            'eng',
        );

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_page_view'));
    }

    public function testSearchWithSpaceAndQuery(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $query = $this->createMock(Query::class);
        $query->method('setHint')->willReturnSelf();
        $query->method('getResult')->willReturn([[$page, 'contentHtml' => '<p>welcome</p>']]);

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('from')->willReturnSelf();
        $qb->method('innerJoin')->willReturnSelf();
        $qb->method('leftJoin')->willReturnSelf();
        $qb->method('where')->willReturnSelf();
        $qb->method('andWhere')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('createQueryBuilder')->willReturn($qb);

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            searchService: new WikiSearchService($em),
        );
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->search(Request::create('/search?space=eng&q=welcome'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('search', (string) $response->getContent());
    }

    public function testDenyWhenCannotCreate(): void
    {
        $checker = $this->createMock(WikiAccessCheckerInterface::class);
        $checker->method('canCreate')->willReturn(false);

        $controller = $this->controller(accessChecker: $checker);
        WikiControllerContainerBuilder::bind($controller, new TestUser());

        $this->expectException(AccessDeniedHttpException::class);
        $controller->newPage(Request::create('/new'), 'eng');
    }

    public function testEditPostRejectsInvalidCsrf(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'welcome', 'Welcome');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hi</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findBySlug')->willReturn($page);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $request = $this->createWikiPageFormRequest($container, 'invalid-token-id', [
            'title'   => 'Updated',
            'content' => '<p>Updated</p>',
        ]);

        // REQ-TWIG-005: the Form's own CSRF field now guards the page form; an invalid token re-renders the form (422).
        $pageRepo->expects(self::never())->method('save');
        $response = $controller->editPage($request, 'eng', 'welcome');
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    }

    public function testNewPagePostRejectsInvalidCsrf(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $request = $this->createWikiPageFormRequest($container, 'invalid-token-id', [
            'title'   => 'New doc',
            'content' => '<p>Body</p>',
        ]);

        $response = $controller->newPage($request, 'eng');
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('page_edit', (string) $response->getContent());
    }

    public function testNewPagePostRerendersOnDuplicateSlug(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('countBySpaceAndSlug')->willReturn(1);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->newPage(
            $this->createWikiPageFormRequest($container, 'wiki_new_' . $space->getId(), [
                'title'   => 'Duplicate',
                'content' => '<p>Body</p>',
            ]),
            'eng',
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('page_edit', (string) $response->getContent());
        // 1.12: a catalogue key (TranslatableMessage without a translator), not the service's English message.
        $errors = $this->flashes($container, 'error');
        self::assertCount(1, $errors);
        $this->assertTranslatable($errors[0], 'wiki.page.error.slug_exists');
    }

    public function testNewPagePostFlashesInvalidSlugAndOtherErrorsAsCatalogueMessages(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);
        $controller->newPage($this->createWikiPageFormRequest($container, 'wiki_new_' . $space->getId(), ['title' => '!!!', 'content' => '<p>Body</p>']), 'eng');
        $this->assertTranslatable($this->flashes($container, 'error')[0], 'wiki.page.error.invalid_slug');

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('countBySpaceAndSlug')->willThrowException(new WikiUnknownFormatException('Storage refused the page.'));
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);
        $controller->newPage($this->createWikiPageFormRequest($container, 'wiki_new_' . $space->getId(), ['title' => 'Fine', 'content' => '<p>Body</p>']), 'eng');
        $this->assertTranslatable($this->flashes($container, 'error')[0], 'wiki.page.error.save_failed', ['%reason%' => 'Storage refused the page.']);

        // 1.41 (audit SH-L1): any other InvalidArgumentException (Doctrine's ORMInvalidArgumentException is one) is not
        // a refused page: it is not flashed as one.
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('countBySpaceAndSlug')->willThrowException(new InvalidArgumentException('ORM failure.'));
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ORM failure.');
        $controller->newPage($this->createWikiPageFormRequest($container, 'wiki_new_' . $space->getId(), ['title' => 'Fine', 'content' => '<p>Body</p>']), 'eng');
    }

    public function testImportSpaceNotFoundWhenImportExportDisabled(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            importExportEnabled: false,
        );
        WikiControllerContainerBuilder::bind($controller, $user);

        $this->expectException(NotFoundHttpException::class);
        $controller->importSpace(Request::create('/import', 'POST'), 'eng');
    }

    public function testExportSpaceUsesOutlineWhenFormatAuto(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'intro', 'Intro');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hello</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([$page]);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->exportSpace(Request::create('/export?format=auto'), 'eng');

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        @unlink($response->getFile()->getPathname());
    }

    public function testImportSpaceRejectsOversizedUpload(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            maxUploadBytes: 10,
        );
        $container = WikiControllerContainerBuilder::bind($controller, $user);

        $temp = tempnam(sys_get_temp_dir(), 'wiki-upload-');
        file_put_contents($temp, str_repeat('x', 20));

        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
        ], [], [
            'archive' => new UploadedFile($temp, 'archive.zip', 'application/zip', null, true),
        ]);

        $response = $controller->importSpace($request, 'eng');

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        @unlink($temp);
    }

    public function testImportSpaceHandlesImporterException(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $zipPath = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($zipPath, 'not-a-valid-zip');

        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
        ], [], [
            'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
        ]);

        $response = $controller->importSpace($request, 'eng');

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        $this->assertTranslatable($this->flashes($container, 'error')[0], 'wiki.import.failed', ['%reason%' => 'Unable to open ZIP archive.']);
        @unlink($zipPath);
    }

    public function testImportSpaceFlashesWarningMessages(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $sourceDir = sys_get_temp_dir() . '/wiki-upload-src-' . bin2hex(random_bytes(4));
        mkdir($sourceDir);
        file_put_contents($sourceDir . '/intro.md', <<<'MD'
---
title: Intro
wiki_slug: intro
---
Welcome.
MD);

        $zipPath = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(4)) . '.zip';
        $zip     = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFile($sourceDir . '/intro.md', 'intro.md');
        $zip->close();

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $page     = new WikiPage($space, 'intro', 'Intro');
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([$page]);
        $pageRepo->method('countBySpaceAndSlug')->willReturn(1);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
        ], [], [
            'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
        ]);

        $response = $controller->importSpace($request, 'eng');

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        $this->assertTranslatable($this->flashes($container, 'success')[0], 'wiki.import.success');
        $report = $this->flashes($container, 'info')[0];
        self::assertInstanceOf(TranslatableMessage::class, $report);
        self::assertSame('wiki.import.report', $report->getMessage());
        self::assertSame(['%created%', '%updated%', '%skipped%', '%failed%'], array_keys($report->getParameters()));
        self::assertNotEmpty($this->flashes($container, 'warning'));
        unlink($sourceDir . '/intro.md');
        rmdir($sourceDir);
        @unlink($zipPath);
    }

    public function testImportSpaceFlashesTheAttachmentCountsOfAJsonExport(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $zipPath = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(4)) . '.zip';
        $zip     = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('metadata.json', '{"exportVersion": 1}');
        // 2.11.0 (audit ZKU-L-3): over WikiImportReport::MAX_MESSAGES messages (one per orphan document).
        $orphans = [];
        for ($i = 0; $i < WikiImportReport::MAX_MESSAGES + 4; ++$i) {
            $orphans['o' . $i] = ['id' => 'o' . $i, 'title' => 'Orphan ' . $i, 'parentDocumentId' => 'gone', 'data' => ['type' => 'doc']];
        }
        $zip->addFromString('Docs.json', json_encode(['documents' => ['d' => ['id' => 'd', 'title' => 'Intro', 'data' => ['type' => 'doc', 'content' => [
            ['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=11111111-2222-4333-8444-555555555555']],
        ]]]] + $orphans], JSON_THROW_ON_ERROR));
        $zip->close();

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([]);
        $pageRepo->method('countBySpaceAndSlug')->willReturn(0);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);
        $request    = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
            'format' => 'outline_json',
        ], [], [
            'archive' => new UploadedFile($zipPath, 'export.zip', 'application/zip', null, true),
        ]);

        $response = $controller->importSpace($request, 'eng');

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        $this->assertTranslatable($this->flashes($container, 'info')[1], 'wiki.import.attachments_report', ['%imported%' => 0, '%skipped%' => 1]);
        $warnings = $this->flashes($container, 'warning');
        self::assertCount(WikiImportReport::MAX_MESSAGES + 1, $warnings);
        $this->assertTranslatable($warnings[WikiImportReport::MAX_MESSAGES], 'wiki.import.more_messages', ['%count%' => 5]);
        @unlink($zipPath);
    }

    public function testImportSpaceImportsZipWithFormatOption(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $sourceDir = sys_get_temp_dir() . '/wiki-upload-src-' . bin2hex(random_bytes(4));
        mkdir($sourceDir);
        file_put_contents($sourceDir . '/intro.md', <<<'MD'
---
title: Intro
wiki_slug: intro
---
Welcome.
MD);

        $zipPath = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(4)) . '.zip';
        $zip     = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFile($sourceDir . '/intro.md', 'intro.md');
        $zip->close();

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([]);
        $pageRepo->method('countBySpaceAndSlug')->willReturn(0);
        $pageRepo->expects(self::exactly(2))->method('save');

        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('getNextRevisionNumber')->willReturn(1);
        $revisionRepo->expects(self::once())->method('save');

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, revisionRepository: $revisionRepo);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
            'format' => WikiInterchangeFormat::Outline->value,
        ], [], [
            'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
        ]);

        try {
            $response = $controller->importSpace($request, 'eng');
            self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        } finally {
            unlink($sourceDir . '/intro.md');
            rmdir($sourceDir);
            @unlink($zipPath);
        }
    }

    public function testImportSpaceUsesAutoFormatFallback(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $sourceDir = sys_get_temp_dir() . '/wiki-upload-src-' . bin2hex(random_bytes(4));
        mkdir($sourceDir);
        file_put_contents($sourceDir . '/intro.md', <<<'MD'
---
title: Intro
wiki_slug: intro
---
Welcome.
MD);

        $zipPath = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(4)) . '.zip';
        $zip     = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFile($sourceDir . '/intro.md', 'intro.md');
        $zip->close();

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([]);
        $pageRepo->method('countBySpaceAndSlug')->willReturn(0);
        $pageRepo->method('save');

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
            'format' => 'not-a-format',
        ], [], [
            'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
        ]);

        try {
            $response = $controller->importSpace($request, 'eng');
            self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        } finally {
            unlink($sourceDir . '/intro.md');
            rmdir($sourceDir);
            @unlink($zipPath);
        }
    }

    public function testExportSpaceUsesAutoFormatFallback(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'intro', 'Intro');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hello</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([$page]);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->exportSpace(
            Request::create('/export?format=' . WikiInterchangeFormat::Auto->value),
            'eng',
        );

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        @unlink($response->getFile()->getPathname());
    }

    public function testExportSpaceFallsBackWhenFormatInvalid(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'intro', 'Intro');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hello</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([$page]);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->exportSpace(Request::create('/export?format=not-valid'), 'eng');

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        @unlink($response->getFile()->getPathname());
    }

    public function testImportSpaceRedirectsWhenCopyFails(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $upload = $this->createMock(UploadedFile::class);
        $upload->method('getClientOriginalExtension')->willReturn('zip');
        $upload->method('getPathname')->willReturn('/tmp/does-not-exist-' . bin2hex(random_bytes(4)) . '.zip');
        $upload->method('getSize')->willReturn(100);
        // REQ-TWIG-005: the upload now goes through WikiImportType's FileType, which rejects an invalid upload.
        $upload->method('isValid')->willReturn(true);

        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
        ], [], [
            'archive' => $upload,
        ]);

        $response = $controller->importSpace($request, 'eng');

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
    }

    public function testDenyUnlessFeatureFallsBackToCanAccess(): void
    {
        $checker = $this->createMock(WikiAccessCheckerInterface::class);
        $checker->expects(self::once())->method('canAccess')->willReturn(false);

        $controller = $this->controller(accessChecker: $checker);
        WikiControllerContainerBuilder::bind($controller, new TestUser());
        $method = new ReflectionMethod(WikiManageController::class, 'denyUnlessFeature');

        $this->expectException(AccessDeniedHttpException::class);
        $method->invoke($controller, 'unknown');
    }

    public function testDenyUnlessFeatureSkippedWhenAllowUnauthenticated(): void
    {
        $checker = $this->createMock(WikiAccessCheckerInterface::class);
        $checker->expects(self::never())->method(self::anything());

        $controller = $this->controller(accessChecker: $checker, allowUnauthenticated: true);
        $method     = new ReflectionMethod(WikiManageController::class, 'denyUnlessFeature');

        $method->invoke($controller, 'list');
        self::assertTrue(true);
    }

    public function testDenyWhenCannotExport(): void
    {
        $checker = $this->createMock(WikiAccessCheckerInterface::class);
        $checker->method('canExport')->willReturn(false);

        $controller = $this->controller(accessChecker: $checker);
        WikiControllerContainerBuilder::bind($controller, new TestUser());

        $this->expectException(AccessDeniedHttpException::class);
        $controller->exportSpace(Request::create('/export'), 'eng');
    }

    public function testExportSpaceReturnsZipDownload(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'intro', 'Intro');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hello</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([$page]);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->exportSpace(Request::create('/export?format=outline'), 'eng');

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertFileExists($response->getFile()->getPathname());
        @unlink($response->getFile()->getPathname());
    }

    public function testExportSpaceSetsZipContentTypeWithoutMimeGuessing(): void
    {
        // symfony/mime is not a dependency: prepare() must not need to guess the type.
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $page  = new WikiPage($space, 'intro', 'Intro');
        $page->setCurrentRevision(new WikiPageRevision($page, 1, '<p>Hello</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([$page]);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $request  = Request::create('/export?format=outline');
        $response = $controller->exportSpace($request, 'eng');
        $path     = $response->getFile()->getPathname();

        try {
            $response->prepare($request);

            self::assertSame('application/zip', $response->headers->get('Content-Type'));
            self::assertSame(
                'attachment; filename=eng-outline-export.zip',
                $response->headers->get('Content-Disposition'),
            );
        } finally {
            @unlink($path);
        }
    }

    public function testExportSpaceWithNoVisiblePagesReturnsZipWithReadme(): void
    {
        // 1.15.1: ZipArchive writes no file for an empty archive, so an empty space used to end in a 500
        // (BinaryFileResponse: "... .zip does not exist"). The README index keeps the archive non-empty.
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([]);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $before   = glob(sys_get_temp_dir() . '/wiki-export-*') ?: [];
        $response = $controller->exportSpace(Request::create('/export?format=outline'), 'eng');
        $path     = $response->getFile()->getPathname();

        try {
            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            $entries = $this->zipEntries($path);
            self::assertSame(['README.md'], array_keys($entries));
            self::assertStringContainsString('# Engineering', $entries['README.md']);
            self::assertStringContainsString('This space has no pages visible to you.', $entries['README.md']);
            // Only the archive itself is left behind (deleted after send); the working directory is gone.
            self::assertSame([$path], array_values(array_diff(glob(sys_get_temp_dir() . '/wiki-export-*') ?: [], $before)));
        } finally {
            @unlink($path);
        }
    }

    public function testExportSpaceReadmeListsTheExportedPages(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $intro = new WikiPage($space, 'intro', 'Intro');
        $setup = new WikiPage($space, 'setup', 'Setup [draft]', $intro);
        $intro->setCurrentRevision(new WikiPageRevision($intro, 1, '<p>Hello</p>', $user));
        $setup->setCurrentRevision(new WikiPageRevision($setup, 1, '<p>Steps</p>', $user));

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([$intro, $setup]);

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $path = $controller->exportSpace(Request::create('/export?format=notion'), 'eng')->getFile()->getPathname();

        try {
            $entries = $this->zipEntries($path);
            self::assertArrayHasKey('README.md', $entries);
            self::assertArrayHasKey('Intro/Intro.md', $entries);
            self::assertStringContainsString("- [Intro](Intro/Intro.md)\n  - [Setup \\[draft\\]](Intro/Setup%20%5Bdraft%5D/Setup%20%5Bdraft%5D.md)\n", $entries['README.md']);
            self::assertStringNotContainsString('no pages visible', $entries['README.md']);
        } finally {
            @unlink($path);
        }
    }

    public function testStaleTokenFromPreviousRequestIsIgnoredOutsideSecuredFirewall(): void
    {
        $space    = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        // 1.10: the index also asks the space checker per space (the 1.x one reads the resolver again).
        $resolver->expects(self::atLeastOnce())->method('listSpacesForUser')->willReturn([$space]);

        $requestStack = new RequestStack();
        $controller   = $this->controller(spaceAccessResolver: $resolver, tokenGuard: new WikiTokenGuard($requestStack));
        // The token storage keeps the user between requests, as it does in a worker without reset.
        WikiControllerContainerBuilder::bind($controller, new TestUser('user-1'));

        $secured = Request::create('/tools/wiki');
        $secured->attributes->set('_firewall_context', 'security.firewall.map.context.main');
        $requestStack->push($secured);
        self::assertSame(Response::HTTP_OK, $controller->index()->getStatusCode());
        $requestStack->pop();

        $requestStack->push(Request::create('/tools/wiki'));
        $this->expectException(AccessDeniedHttpException::class);
        $controller->index();
    }

    public function testExportSpaceFailureLeavesNoTemporaryFiles(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng-fail', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willThrowException(new RuntimeException('export failed'));

        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo);
        WikiControllerContainerBuilder::bind($controller, $user);

        $before = glob(sys_get_temp_dir() . '/wiki-export-*') ?: [];

        try {
            $controller->exportSpace(Request::create('/export?format=outline'), 'eng-fail');
            self::fail('Export should have failed.');
        } catch (RuntimeException $exception) {
            self::assertSame('export failed', $exception->getMessage());
        }

        self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-export-*') ?: []);
    }

    public function testExportSpaceNotFoundWhenImportExportDisabled(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            importExportEnabled: false,
        );
        WikiControllerContainerBuilder::bind($controller, $user);

        $this->expectException(NotFoundHttpException::class);
        $controller->exportSpace(Request::create('/export'), 'eng');
    }

    public function testDenyWhenCannotImport(): void
    {
        $checker = $this->createMock(WikiAccessCheckerInterface::class);
        $checker->method('canImport')->willReturn(false);

        $controller = $this->controller(accessChecker: $checker);
        WikiControllerContainerBuilder::bind($controller, new TestUser());

        $this->expectException(AccessDeniedHttpException::class);
        $controller->importSpace(Request::create('/import', 'POST'), 'eng');
    }

    public function testImportSpaceRedirectsWhenFileMissing(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
        ]);

        $response = $controller->importSpace($request, 'eng');

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
    }

    public function testImportSpaceRejectsNonZipUpload(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $temp    = tempnam(sys_get_temp_dir(), 'wiki-upload-');
        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
        ], [], [
            'archive' => new UploadedFile($temp, 'notes.txt', 'text/plain', null, true),
        ]);

        $response = $controller->importSpace($request, 'eng');

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        @unlink($temp);
    }

    /** Owner rule 2026-11-23 (every dialog loads its content on demand): a refusal inside the dialog is a form error, 422 in place. */
    public function testImportSpaceRefusalFromTheDialogIsAFormErrorNotAFlash(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver, maxUploadBytes: 10);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $temp = tempnam(sys_get_temp_dir(), 'wiki-upload-');
        file_put_contents($temp, str_repeat('x', 20));
        $token = WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId());

        // Too large, not a ZIP and no file: each one 422 with the form, nothing flashed.
        foreach ([
            [new UploadedFile($temp, 'big.zip', 'application/zip', null, true), 'wiki.import.file_too_large'],
            [new UploadedFile($temp, 'notes.txt', 'text/plain', null, true), 'wiki.import.invalid_archive'],
            [null, 'wiki.import.missing_file'],
        ] as [$file, $key]) {
            $request  = Request::create('/import', 'POST', ['_token' => $token], [], $file instanceof UploadedFile ? ['archive' => $file] : [], ['HTTP_X_NOWO_DIALOG' => '1']);
            $response = $controller->importSpace($request, 'eng');

            self::assertSame(422, $response->getStatusCode(), $key);
            self::assertContains('X-Nowo-Dialog', $response->getVary(), $key);
            self::assertSame([], $this->flashes($container, 'error'), $key);
        }
        @unlink($temp);
    }

    public function testImportSpaceRefusalWithoutTheDialogStaysAFlashAndARedirect(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);
        $request    = Request::create('/import', 'POST', ['_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId())]);

        $response = $controller->importSpace($request, 'eng');

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        self::assertCount(1, $this->flashes($container, 'error'));
    }

    /** 2.17.0: the copy of an uploaded archive cannot be read by somebody else, whatever the umask, and goes afterwards. */
    public function testTheCopyOfAnUploadIsPrivate(): void
    {
        $space    = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $before = glob(sys_get_temp_dir() . '/wiki-upload-*') ?: [];
        $copies = [];
        $pages  = $this->createMock(WikiPageRepositoryInterface::class);
        $pages->method('findActiveBySpace')->willReturnCallback(static function () use ($before, &$copies): array {
            clearstatcache();
            foreach (array_diff(glob(sys_get_temp_dir() . '/wiki-upload-*') ?: [], $before) as $path) {
                $copies[$path] = fileperms($path) & 0o777;
            }

            return [];
        });
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pages);
        $container  = WikiControllerContainerBuilder::bind($controller, new TestUser('user-1'));
        $source     = sys_get_temp_dir() . '/wiki-private-' . bin2hex(random_bytes(4)) . '.zip';
        $zip        = new ZipArchive();
        $zip->open($source, ZipArchive::CREATE);
        $zip->addFromString('bad.md', "---\nwiki_slug: not a slug\n---\nText");
        $zip->close();

        $umask = umask(022);
        try {
            $controller->importSpace(Request::create('/import', 'POST', [
                '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
            ], [], ['archive' => new UploadedFile($source, 'archive.zip', 'application/zip', null, true)]), 'eng');
        } finally {
            umask($umask);
            unlink($source);
        }

        self::assertSame([0o700], array_values($copies));
        self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-upload-*') ?: []);
    }

    /** 2.17.0: a controller built without $importEvents reports the import to the $accessEvents it was given. */
    public function testImportIsReportedByAControllerBuiltByHand(): void
    {
        $space    = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');
        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);
        $announced  = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WikiEvents::SPACE_ACCESS_CHANGED, static function (WikiSpaceAccessChangedEvent $event) use (&$announced): void {
            $announced[] = $event->after;
        });

        $controller = $this->controller(spaceAccessResolver: $resolver, accessEvents: new WikiSpaceAccessEvents($this->createStub(WikiSpaceRepositoryInterface::class), $dispatcher));
        $container  = WikiControllerContainerBuilder::bind($controller, new TestUser('user-1'));
        $zipPath    = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(4)) . '.zip';
        $zip        = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('bad.md', "---\nwiki_slug: not a slug\n---\nText");
        $zip->close();

        try {
            $controller->importSpace(Request::create('/import', 'POST', [
                '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
            ], [], ['archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true)]), 'eng');
        } finally {
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
        }

        self::assertSame([['format' => 'auto', 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 1]], $announced);
    }

    public function testImportSpaceImportsZipArchive(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $sourceDir = sys_get_temp_dir() . '/wiki-upload-src-' . bin2hex(random_bytes(4));
        mkdir($sourceDir);
        file_put_contents($sourceDir . '/intro.md', <<<'MD'
---
title: Intro
wiki_slug: intro
---
Welcome.
MD);

        $zipPath = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(4)) . '.zip';
        $zip     = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFile($sourceDir . '/intro.md', 'intro.md');
        $zip->close();

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([]);
        $pageRepo->method('countBySpaceAndSlug')->willReturn(0);
        $pageRepo->expects(self::exactly(2))->method('save');

        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('getNextRevisionNumber')->willReturn(1);
        $revisionRepo->expects(self::once())->method('save');

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            revisionRepository: $revisionRepo,
        );
        $container = WikiControllerContainerBuilder::bind($controller, $user);

        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
        ], [], [
            'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
        ]);

        try {
            $response = $controller->importSpace($request, 'eng');
            self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        } finally {
            unlink($sourceDir . '/intro.md');
            rmdir($sourceDir);
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
        }
    }

    public function testImportSpaceFromTheDialogAnswers204AndTheRedirect(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $sourceDir = sys_get_temp_dir() . '/wiki-upload-src-' . bin2hex(random_bytes(4));
        mkdir($sourceDir);
        file_put_contents($sourceDir . '/intro.md', <<<'MD'
---
title: Intro
wiki_slug: intro
---
Welcome.
MD);

        $zipPath = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(4)) . '.zip';
        $zip     = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFile($sourceDir . '/intro.md', 'intro.md');
        $zip->close();

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('findActiveBySpace')->willReturn([]);
        $pageRepo->method('countBySpaceAndSlug')->willReturn(0);
        $pageRepo->expects(self::exactly(2))->method('save');

        $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $revisionRepo->method('getNextRevisionNumber')->willReturn(1);
        $revisionRepo->expects(self::once())->method('save');

        $controller = $this->controller(
            spaceAccessResolver: $resolver,
            pageRepository: $pageRepo,
            revisionRepository: $revisionRepo,
        );
        $container = WikiControllerContainerBuilder::bind($controller, $user);

        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
        ], [], [
            'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
        ], ['HTTP_X_NOWO_DIALOG' => '1']);

        try {
            $response = $controller->importSpace($request, 'eng');
            self::assertSame(204, $response->getStatusCode());
            self::assertSame('/generated/nowo_wiki_space', $response->headers->get('X-Nowo-Redirect'));
        } finally {
            unlink($sourceDir . '/intro.md');
            rmdir($sourceDir);
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
        }
    }

    /**
     * 2.14.0 (WK-IMPORT-HOST): the GET fragment, the full page and the 422 answer render web_ui.templates.import_export_form
     * (the default one without it) with the same variables plus dialog and actions_order; the checks in front stay.
     */
    public function testTheImportExportDialogContentIsTheHostTemplate(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        foreach ([['host/_import.html.twig', ['import_export_form' => 'host/_import.html.twig'], 'cancel_first'], ['@NowoWikiBundle/manage/_import_export_form.html.twig', [], 'primary_first']] as [$template, $override, $order]) {
            $factory    = $this->importDialogFactory($override);
            $controller = $this->controller(spaceAccessResolver: $resolver, pageFactory: $factory, importExportActionsOrder: $order);
            $twig       = $this->capturingTwig();
            $container  = WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);

            // The GET fragment.
            $get = Request::create('/import');
            $get->headers->set('X-Nowo-Dialog', '1');
            $response = $controller->importSpace($get, 'eng');
            self::assertSame($template, $response->getContent());
            self::assertTrue($twig->context['dialog']);
            self::assertSame($order, $twig->context['actions_order']);
            self::assertSame(['import_form', 'export_links', 'bundle', 'dialog', 'actions_order'], array_keys($twig->context));

            // The full page: the host's template name reaches the page, dialog false.
            $response = $controller->importSpace(Request::create('/import'), 'eng');
            self::assertSame('@NowoWikiBundle/manage/import_export.html.twig', $response->getContent());
            self::assertFalse($twig->context['dialog']);
            self::assertSame($order, $twig->context['actions_order']);
            self::assertSame($template, $twig->context['form_template']);

            // The 422 answer of a refused upload.
            $post     = Request::create('/import', 'POST', ['_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId())], [], [], ['HTTP_X_NOWO_DIALOG' => '1']);
            $response = $controller->importSpace($post, 'eng');
            self::assertSame(422, $response->getStatusCode());
            self::assertSame($template, $response->getContent());
            self::assertTrue($twig->context['dialog']);
            self::assertSame($order, $twig->context['actions_order']);
        }
    }

    /**
     * 2.14.0: a done import from the dialog answers 204 + X-Nowo-Redirect to the space and keeps every report flash;
     * without the dialog header the 302 stays.
     */
    public function testAnImportFromTheDialogAnswers204WithTheReportFlashes(): void
    {
        foreach ([true, false] as $dialog) {
            $user  = new TestUser('user-1');
            $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

            $sourceDir = sys_get_temp_dir() . '/wiki-upload-src-' . bin2hex(random_bytes(4));
            mkdir($sourceDir);
            file_put_contents($sourceDir . '/intro.md', "---\ntitle: Intro\nwiki_slug: intro\n---\nWelcome.\n");
            $zipPath = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(4)) . '.zip';
            $zip     = new ZipArchive();
            $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            $zip->addFile($sourceDir . '/intro.md', 'intro.md');
            $zip->close();

            $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
            $resolver->method('listSpacesForUser')->willReturn([$space]);
            $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
            $pageRepo->method('findActiveBySpace')->willReturn([]);
            $pageRepo->method('countBySpaceAndSlug')->willReturn(0);
            $revisionRepo = $this->createMock(WikiPageRevisionRepositoryInterface::class);
            $revisionRepo->method('getNextRevisionNumber')->willReturn(1);

            $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, revisionRepository: $revisionRepo);
            $container  = WikiControllerContainerBuilder::bind($controller, $user);
            $request    = Request::create('/import', 'POST', ['_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId())], [], [
                'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
            ], $dialog ? ['HTTP_X_NOWO_DIALOG' => '1'] : []);

            try {
                $response = $controller->importSpace($request, 'eng');
                self::assertSame($dialog ? 204 : 302, $response->getStatusCode());
                self::assertSame($dialog ? '/generated/nowo_wiki_space' : null, $response->headers->get('X-Nowo-Redirect'));
                $this->assertTranslatable($this->flashes($container, 'success')[0], 'wiki.import.success');
                self::assertSame('wiki.import.report', $this->flashes($container, 'info')[0]->getMessage());
            } finally {
                unlink($sourceDir . '/intro.md');
                rmdir($sourceDir);
                if (is_file($zipPath)) {
                    unlink($zipPath);
                }
            }
        }
    }

    public function testNewPageRefusedByTheQuotaShowsTheReasonAndWritesNothing(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->method('countBySpaceAndSlug')->willReturn(0);
        $pageRepo->expects(self::never())->method('save');

        $seen       = [];
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, quota: $this->refusingQuota('Your plan allows 10 pages.', $seen));
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->newPage($this->createWikiPageFormRequest($container, 'wiki_new_' . $space->getId(), ['title' => 'New doc']), 'eng');

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame(['Your plan allows 10 pages.'], $this->flashes($container, 'error'));
        self::assertCount(1, $seen);
        self::assertSame(WikiQuotaCheckEvent::PAGE_CREATE, $seen[0]->action);
        self::assertSame($space, $seen[0]->space);
        self::assertSame(1, $seen[0]->count);
        self::assertNull($seen[0]->page);
    }

    public function testImportSpaceRefusedByTheQuotaFlashesTheReasonAndImportsNothing(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $pageRepo = $this->createMock(WikiPageRepositoryInterface::class);
        $pageRepo->expects(self::never())->method('save');

        $seen       = [];
        $controller = $this->controller(spaceAccessResolver: $resolver, pageRepository: $pageRepo, quota: $this->refusingQuota('No more pages on this plan.', $seen));
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $zipPath = tempnam(sys_get_temp_dir(), 'wiki-quota-');
        $zip     = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::OVERWRITE));
        $zip->addFromString('one.md', "# One\n");
        $zip->addFromString('two.md', "# Two\n");
        $zip->addFromString('notes.txt', 'not a document');
        $zip->close();
        $bytes   = (int) filesize($zipPath);
        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
        ], [], [
            'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
        ]);

        try {
            $response = $controller->importSpace($request, 'eng');
        } finally {
            @unlink($zipPath);
        }

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        self::assertSame(['No more pages on this plan.'], $this->flashes($container, 'error'));
        self::assertSame(WikiQuotaCheckEvent::IMPORT, $seen[0]->action);
        // Audit GV-M1: every Markdown document of the archive.
        self::assertSame(2, $seen[0]->count);
        self::assertSame($bytes, $seen[0]->bytes);
    }

    /** A host's quota refusal is a finished text: inside the dialog it is a form error (422), not a flash. */
    public function testImportSpaceQuotaRefusalFromTheDialogIsAFormError(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $seen       = [];
        $controller = $this->controller(spaceAccessResolver: $resolver, quota: $this->refusingQuota('No more pages on this plan.', $seen));
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $zipPath = tempnam(sys_get_temp_dir(), 'wiki-quota-');
        $zip     = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::OVERWRITE));
        $zip->addFromString('one.md', "# One\n");
        $zip->close();
        $request = Request::create('/import', 'POST', ['_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId())], [], [
            'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
        ], ['HTTP_X_NOWO_DIALOG' => '1']);

        try {
            $response = $controller->importSpace($request, 'eng');
        } finally {
            @unlink($zipPath);
        }

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $this->flashes($container, 'error'));
        self::assertSame(WikiQuotaCheckEvent::IMPORT, $seen[0]->action);
    }

    /** With a listener the archive is read before the check: a broken one fails as it does without one, unasked. */
    public function testImportSpaceWithABrokenArchiveNeverAsksTheQuota(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $seen       = [];
        $controller = $this->controller(spaceAccessResolver: $resolver, quota: $this->refusingQuota('No.', $seen));
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $zipPath = tempnam(sys_get_temp_dir(), 'wiki-quota-');
        file_put_contents($zipPath, str_repeat('x', 300));
        $request = Request::create('/import', 'POST', [
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_import_' . $space->getId()),
        ], [], [
            'archive' => new UploadedFile($zipPath, 'archive.zip', 'application/zip', null, true),
        ]);

        try {
            $response = $controller->importSpace($request, 'eng');
        } finally {
            @unlink($zipPath);
        }

        self::assertTrue($response->isRedirect('/generated/nowo_wiki_space'));
        self::assertSame([], $seen);
        $this->assertTranslatable($this->flashes($container, 'error')[0], 'wiki.import.failed', ['%reason%' => 'Unable to open ZIP archive.']);
    }

    public function testImportSpaceRejectsInvalidCsrf(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        WikiControllerContainerBuilder::bind($controller, $user);

        $this->expectException(AccessDeniedHttpException::class);
        $controller->importSpace(Request::create('/import', 'POST'), 'eng');
    }

    public function testAskAiPostReturnsAnswer(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $aiAssistant = $this->createMock(WikiAiAssistantInterface::class);
        $aiAssistant->method('isAvailable')->willReturn(true);
        $aiAssistant->method('ask')->willReturn(new WikiAiAnswer('Use the runbook.', []));

        $controller = $this->controller(spaceAccessResolver: $resolver, aiAssistant: $aiAssistant);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->askAi(Request::create('/ask', 'POST', [
            'q'      => 'How do I deploy?',
            'space'  => 'eng',
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_ai_ask'),
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('ai_ask', (string) $response->getContent());
    }

    /**
     * 1.53 (lazy dialogs): the index's AI dialog loads the ask page (X-Nowo-Dialog: 1) and posts inside it: the
     * fragment, with the answer, varying on the header; a forged token is refused as on the page.
     */
    public function testAskAiAnswersTheDialogWithItsFragment(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $aiAssistant = $this->createMock(WikiAiAssistantInterface::class);
        $aiAssistant->method('isAvailable')->willReturn(true);
        $aiAssistant->method('ask')->willReturn(new WikiAiAnswer('Use the runbook.', []));

        $controller = $this->controller(spaceAccessResolver: $resolver, aiAssistant: $aiAssistant);
        $twig       = $this->capturingTwig();
        $container  = WikiControllerContainerBuilder::bind($controller, $user, ['twig' => $twig]);

        $open = Request::create('/ask');
        $open->headers->set('X-Nowo-Dialog', '1');
        $response = $controller->askAi($open);
        self::assertSame('@NowoWikiBundle/manage/_ai_ask_form.html.twig', $response->getContent());
        self::assertContains('X-Nowo-Dialog', $response->getVary());
        self::assertNull($twig->context['answer']);

        $ask = Request::create('/ask', 'POST', ['q' => 'How do I deploy?', 'space' => 'eng', '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_ai_ask')]);
        $ask->headers->set('X-Nowo-Dialog', '1');
        $response = $controller->askAi($ask);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('@NowoWikiBundle/manage/_ai_ask_form.html.twig', $response->getContent());
        self::assertSame('Use the runbook.', $twig->context['answer']);

        $forged = Request::create('/ask', 'POST', ['q' => 'x']);
        $forged->headers->set('X-Nowo-Dialog', '1');
        $this->expectException(AccessDeniedHttpException::class);
        $controller->askAi($forged);
    }

    public function testAskAiPostRejectsEmptyQuestion(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $aiAssistant = $this->createMock(WikiAiAssistantInterface::class);
        $aiAssistant->method('isAvailable')->willReturn(true);

        $controller = $this->controller(spaceAccessResolver: $resolver, aiAssistant: $aiAssistant);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->askAi(Request::create('/ask', 'POST', [
            'q'      => '   ',
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_ai_ask'),
        ]));

        self::assertStringContainsString('ai_ask', (string) $response->getContent());
    }

    public function testAskAiPostHandlesAssistantFailure(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $aiAssistant = $this->createMock(WikiAiAssistantInterface::class);
        $aiAssistant->method('isAvailable')->willReturn(true);
        $aiAssistant->method('ask')->willThrowException(new RuntimeException('AI down'));

        $controller = $this->controller(spaceAccessResolver: $resolver, aiAssistant: $aiAssistant);
        $container  = WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->askAi(Request::create('/ask', 'POST', [
            'q'      => 'question',
            '_token' => WikiControllerContainerBuilder::csrfToken($container, 'wiki_ai_ask'),
        ]));

        self::assertStringContainsString('ai_ask', (string) $response->getContent());
    }

    public function testAskAiPostRejectsInvalidCsrf(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $aiAssistant = $this->createMock(WikiAiAssistantInterface::class);
        $aiAssistant->method('isAvailable')->willReturn(true);

        $controller = $this->controller(spaceAccessResolver: $resolver, aiAssistant: $aiAssistant);
        WikiControllerContainerBuilder::bind($controller, $user);

        $this->expectException(AccessDeniedHttpException::class);
        $controller->askAi(Request::create('/ask', 'POST', ['q' => 'question']));
    }

    public function testAskAiWithSpaceSlug(): void
    {
        $user  = new TestUser('user-1');
        $space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::User, 'user-1');

        $resolver = $this->createMock(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$space]);

        $controller = $this->controller(spaceAccessResolver: $resolver);
        WikiControllerContainerBuilder::bind($controller, $user);

        $response = $controller->askAi(Request::create('/ask?space=eng&q=deploy'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * @param array<string, string> $fields
     */
    private function createWikiPageFormRequest(Container $container, string $actionTokenId, array $fields = []): Request
    {
        return Request::create('/submit', 'POST', [
            'wiki_page_form' => array_merge([
                'title'   => 'Title',
                'content' => '<p>Content</p>',
                '_token'  => WikiControllerContainerBuilder::csrfToken($container, $actionTokenId),
            ], $fields),
        ]);
    }

    private function createSearchService(array $rows): WikiSearchService
    {
        $query = $this->createMock(Query::class);
        $query->method('setHint')->willReturnSelf();
        $query->method('getResult')->willReturn($rows);

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('from')->willReturnSelf();
        $qb->method('innerJoin')->willReturnSelf();
        $qb->method('leftJoin')->willReturnSelf();
        $qb->method('where')->willReturnSelf();
        $qb->method('andWhere')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('createQueryBuilder')->willReturn($qb);

        return new WikiSearchService($em);
    }

    private function controller(
        ?WikiAccessCheckerInterface $accessChecker = null,
        ?WikiSpaceAccessResolverInterface $spaceAccessResolver = null,
        ?WikiPageRepositoryInterface $pageRepository = null,
        ?WikiPageRevisionRepositoryInterface $revisionRepository = null,
        ?WikiPageService $pageService = null,
        ?WikiSearchService $searchService = null,
        ?WikiAiAssistantInterface $aiAssistant = null,
        bool $importExportEnabled = true,
        int $maxUploadBytes = 52428800,
        bool $allowUnauthenticated = false,
        ?WikiTokenGuard $tokenGuard = null,
        array $pagination = WikiManageController::DEFAULT_PAGINATION,
        array $editor = ['tiptap_config' => 'notion'],
        ?WikiTenantPaths $tenantPaths = null,
        ?WikiRevisionBodyRenderer $bodyRenderer = null,
        ?WikiCollabService $collab = null,
        ?WikiHistoryTimeline $timeline = null,
        ?WikiCommentsPanel $commentsPanel = null,
        ?WikiQuotaGate $quota = null,
        ?WikiTreeRail $treeRail = null,
        array $layout = [],
        ?WikiQuickAccess $quickAccess = null,
        ?WikiBacklinks $backlinks = null,
        ?WikiRenderedRevisionDiff $renderedDiff = null,
        ?WikiReadableSpaces $readableSpaces = null,
        ?WikiPageFactory $pageFactory = null,
        ?array $templates = null,
        string $importExportActionsOrder = 'primary_first',
        ?WikiSpaceAccessEvents $accessEvents = null,
    ): WikiManageController {
        $accessChecker ??= $this->createConfiguredMock(WikiAccessCheckerInterface::class, [
            'canAccess'      => true,
            'canList'        => true,
            'canCreate'      => true,
            'canEdit'        => true,
            'canViewHistory' => true,
            'canArchive'     => true,
            'canAskAi'       => true,
            'canImport'      => true,
            'canExport'      => true,
        ]);

        $pageRepository ??= $this->createMock(WikiPageRepositoryInterface::class);
        $revisionRepository ??= $this->createMock(WikiPageRevisionRepositoryInterface::class);
        $pageService ??= new WikiPageService(
            $pageRepository,
            $revisionRepository,
            new WikiSlugger(),
            new WikiHtmlSanitizer(),
            new EventDispatcher(),
        );

        return new WikiManageController(
            $accessChecker,
            $spaceAccessResolver ?? $this->createMock(WikiSpaceAccessResolverInterface::class),
            $pageRepository,
            $revisionRepository,
            $pageService,
            new WikiPageTreeBuilder(),
            new WikiRevisionDiffService($revisionRepository),
            $searchService ?? new WikiSearchService($this->createMock(EntityManagerInterface::class)),
            $aiAssistant ?? new NullWikiAiAssistant(),
            $this->documentImporter($pageRepository, $pageService),
            $this->documentExporter($pageRepository),
            new WikiArchiveHelper(),
            $this->routes,
            $templates ?? $this->templates,
            null,
            $editor,
            ['enabled' => $importExportEnabled, 'max_upload_bytes' => $maxUploadBytes],
            $allowUnauthenticated,
            $tokenGuard,
            $pagination,
            pageFactory: $pageFactory,
            tenantPaths: $tenantPaths,
            bodyRenderer: $bodyRenderer,
            collab: $collab,
            timeline: $timeline,
            commentsPanel: $commentsPanel,
            quota: $quota,
            treeRail: $treeRail,
            layout: $layout,
            quickAccess: $quickAccess,
            backlinks: $backlinks,
            renderedDiff: $renderedDiff,
            readableSpaces: $readableSpaces,
            accessEvents: $accessEvents,
            importExportActionsOrder: $importExportActionsOrder,
        );
    }

    /**
     * 1.21: a quota gate whose listener refuses every check with the reason, recording what it was asked.
     *
     * @param list<WikiQuotaCheckEvent> $seen
     */
    private function refusingQuota(string $reason, array &$seen): WikiQuotaGate
    {
        $events = new EventDispatcher();
        $events->addListener(WikiEvents::QUOTA_CHECK, static function (WikiQuotaCheckEvent $event) use ($reason, &$seen): void {
            $seen[] = $event;
            $event->deny($reason);
        });

        return new WikiQuotaGate($events);
    }

    /**
     * 1.16: a comments panel whose own guard grants the given comment actions (open threads: 3).
     *
     * @param list<WikiAction> $granted
     */
    private function commentsPanel(WikiSpace $space, array $granted, bool $readViewSource = false): WikiCommentsPanel
    {
        $guard    = new WikiSpaceGuard(new FixedSpaceLocator($space), CallbackSpaceAccessChecker::allowing(...$granted));
        $comments = $this->createStub(WikiCommentRepositoryInterface::class);
        $comments->method('countOpen')->willReturn(3);
        $comments->method('threads')->willReturn([]);
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name): string => '/' . $name);
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('getToken')->willReturnCallback(static fn (string $id): CsrfToken => new CsrfToken($id, 'tok'));

        return new WikiCommentsPanel(
            new WikiCommentService($comments, $guard, new WikiAuthorLabel('s'), new WikiMarkdownRenderer(), new WikiHtmlSanitizer()),
            new SessionWikiPanelStateStore(new RequestStack()),
            $router,
            $csrf,
            ['page_comments' => ['path' => '/c/{path}', 'name' => 'nowo_wiki_page_comments']],
            readViewSource: $readViewSource,
        );
    }

    /**
     * Flash messages of one type stored in the session of the bound container.
     *
     * @return list<mixed>
     */
    private function flashes(Container $container, string $type): array
    {
        /** @var RequestStack $stack */
        $stack = $container->get('request_stack');
        /** @var FlashBagAwareSessionInterface $session */
        $session = $stack->getSession();

        return array_values($session->getFlashBag()->get($type));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function assertTranslatable(mixed $message, string $key, array $parameters = []): void
    {
        self::assertInstanceOf(TranslatableMessage::class, $message);
        self::assertSame([$key, $parameters, 'NowoWikiBundle'], [$message->getMessage(), $message->getParameters(), $message->getDomain()]);
    }

    /**
     * @param array<string, string|null> $templates web_ui.templates
     */
    private function importDialogFactory(array $templates): WikiPageFactory
    {
        $urls = new class(new RouteCollection(), new RequestContext()) extends UrlGenerator {
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return '/generated/' . $name;
            }
        };

        return new WikiPageFactory($urls, $this->routes, new WikiPages(null, $templates), null, WikiPageFactory::TAB_ICONS, true);
    }

    /**
     * Twig stub that keeps the context of the last render.
     */
    private function capturingTwig(): object
    {
        return new class {
            /** @var array<string, mixed> */
            public array $context = [];

            /**
             * @param array<string, mixed> $context
             */
            public function render(string $name, array $context = []): string
            {
                $this->context = $context;

                return $name;
            }
        };
    }

    /**
     * Entry name => contents of a ZIP archive.
     *
     * @return array<string, string>
     */
    private function zipEntries(string $path): array
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            if (!str_ends_with($name, '/')) {
                $entries[$name] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();

        return $entries;
    }

    private function documentImporter(
        WikiPageRepositoryInterface $pageRepository,
        WikiPageService $pageService,
    ): WikiDocumentImporter {
        return new WikiDocumentImporter(
            new WikiArchiveHelper(),
            new WikiFormatDetector(new WikiFrontMatterParser()),
            new WikiDocumentTreeReader(new WikiFrontMatterParser()),
            new WikiMarkdownConverter(),
            $pageRepository,
            $pageService,
            new WikiSlugger(),
            jsonImporter: new WikiJsonExportImporter(new WikiJsonExportReader(new WikiArchiveHelper()), new WikiProseMirrorMarkdownWriter(), new WikiMarkdownConverter(), $pageRepository, $pageService, new WikiSlugger()),
        );
    }

    private function documentExporter(WikiPageRepositoryInterface $pageRepository): WikiDocumentExporter
    {
        return new WikiDocumentExporter(
            $pageRepository,
            new WikiPageTreeBuilder(),
            new WikiMarkdownConverter(),
            new WikiFrontMatterParser(),
        );
    }
}
