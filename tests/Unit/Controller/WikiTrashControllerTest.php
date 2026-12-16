<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Controller;

use Closure;
use DateTimeInterface;
use Doctrine\ORM\EntityManager;
use LogicException;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\ShowPage;
use Nowo\WikiBundle\Controller\WikiTrashController;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiQuotaCheckEvent;
use Nowo\WikiBundle\History\WikiAuthorLabel;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiTrashRepository;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Service\WikiQuotaGate;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\FixedSpaceLocator;
use Nowo\WikiBundle\Tests\Support\PageFixtures;
use Nowo\WikiBundle\Tests\Support\SqliteWikiEntityManager;
use Nowo\WikiBundle\Tests\Support\WikiControllerContainerBuilder;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Nowo\WikiBundle\Ui\WikiPageFactory;
use Nowo\WikiBundle\Ui\WikiPages;
use Nowo\WikiBundle\User\WikiUserDirectoryInterface;
use Nowo\WikiBundle\User\WikiUsers;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use function array_column;
use function array_diff_key;
use function array_map;
use function sort;

/**
 * 1.14 (T065): Delete, the trash list, Restore and the two-step Purge check the user, the rights and the token.
 */
final class WikiTrashControllerTest extends TestCase
{
    private EntityManager $em;

    private WikiSpace $space;

    private WikiPage $ops;

    private WikiPage $run;

    private WikiPage $vault;

    private WikiPage $plan;

    private WikiTrashService $trash;

    private object $twig;

    private Container $container;

    protected function setUp(): void
    {
        $this->em    = SqliteWikiEntityManager::create();
        $this->space = new WikiSpace('eng', 'Eng', WikiSpaceOwnerScope::Team, 't');
        $this->em->persist($this->space);
        $this->ops   = $this->page('ops', 'Operations');
        $this->run   = $this->page('run', 'Runbooks', $this->ops);
        $this->vault = $this->page('vault', 'Vault');
        $this->plan  = $this->page('plan', 'Plan', $this->vault);
        $pages       = new DoctrineOrmWikiPageRepository($this->em);
        $this->trash = new WikiTrashService($pages, new DoctrineOrmWikiTrashRepository($this->em), $pages, new EventDispatcher(), retentionDays: 14);
        $this->twig  = new class {
            /** @var array<string, mixed> */
            public array $context = [];

            /** @param array<string, mixed> $context */
            public function render(string $name, array $context = []): string
            {
                $this->context = $context;

                return $name;
            }
        };
    }

    public function testDeleteMovesThePageAndItsSubPagesToTheTrash(): void
    {
        $controller = $this->controller();

        $response = $controller->delete($this->post(WikiTrashController::deleteTokenId($this->ops)), 'eng', 'ops');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertTrue($this->ops->isArchived() && $this->run->isArchived());
        self::assertSame(['wiki.trash.deleted', ['%title%' => 'Operations']], $this->flash());

        // An archived (trashed) page is not there any more.
        $this->assertThrows(NotFoundHttpException::class, fn (): RedirectResponse => $controller->delete($this->post(WikiTrashController::deleteTokenId($this->ops)), 'eng', 'ops'));
        $this->assertThrows(NotFoundHttpException::class, fn (): RedirectResponse => $controller->delete($this->post('x'), 'eng', 'nope'));

        // 1.41: read active by a request before another one trashed it: refused under the lock, no second deletion.
        $this->em->getConnection()->executeStatement('UPDATE wiki_pages SET archived_at = NULL WHERE id = ?', [$this->ops->getId()]);
        $this->ops->unarchive();
        $this->assertThrows(NotFoundHttpException::class, fn (): RedirectResponse => $controller->delete($this->post(WikiTrashController::deleteTokenId($this->ops)), 'eng', 'ops'));
    }

    public function testDeleteRefusesASubTreeWithAPageTheUserMayNotSeeOrDelete(): void
    {
        // Audit ZLF-I-1: Runbooks is hidden from the user (then: may not be deleted by them); up to 2.11 it went too.
        $rules = [
            static fn (WikiAction $a, WikiSpace $s, ?WikiPage $p): bool => $a !== WikiAction::View || $p?->getSlug() !== 'run',
            static fn (WikiAction $a, WikiSpace $s, ?WikiPage $p): bool => $a !== WikiAction::Delete || $p?->getSlug() !== 'run',
        ];
        foreach ($rules as $at => $decide) {
            $routes     = $at === 0 ? null : array_diff_key(PageFixtures::routes(), ['page_view' => true]) + ['space_trash' => ['path' => '/t', 'name' => 'nowo_wiki_space_trash']];
            $controller = $this->controller(decide: $decide, routes: $routes);
            $response   = $controller->delete($this->post(WikiTrashController::deleteTokenId($this->ops)), 'eng', 'ops');
            self::assertInstanceOf(RedirectResponse::class, $response);
            /** @var RequestStack $stack */
            $stack = $this->container->get('request_stack');
            /** @var FlashBagAwareSessionInterface $session */
            $session = $stack->getSession();
            $message = $session->getFlashBag()->get('error')[0] ?? null;
            self::assertInstanceOf(TranslatableMessage::class, $message);
            self::assertSame(['wiki.trash.delete_refused', ['%title%' => 'Operations']], [$message->getMessage(), $message->getParameters()]);
        }
        self::assertFalse($this->ops->isArchived() || $this->run->isArchived());
        self::assertSame([], $this->em->getRepository(WikiTrashEntry::class)->findAll());
    }

    public function testDeleteRefusals(): void
    {
        // A page under a hidden page reads as missing; no Delete right; a bad token.
        $this->assertThrows(NotFoundHttpException::class, fn (): RedirectResponse => $this->controller(decide: fn (WikiAction $a, WikiSpace $s, ?WikiPage $p): bool => $p !== $this->vault)->delete($this->post(WikiTrashController::deleteTokenId($this->plan)), 'eng', 'plan'));
        $this->assertThrows(AccessDeniedHttpException::class, fn (): RedirectResponse => $this->controller(decide: static fn (WikiAction $a): bool => $a !== WikiAction::Delete)->delete($this->post(WikiTrashController::deleteTokenId($this->ops)), 'eng', 'ops'));
        $this->assertThrows(AccessDeniedHttpException::class, fn (): RedirectResponse => $this->controller()->delete($this->post('wrong-token-id'), 'eng', 'ops'));
        self::assertFalse($this->ops->isArchived());
    }

    public function testTheTrashListsReadableDeletionsWithRestoreAndPurge(): void
    {
        $this->trash->delete($this->ops);
        $this->trash->delete($this->plan);
        $controller = $this->controller(decide: fn (WikiAction $a, WikiSpace $s, ?WikiPage $p): bool => $p !== $this->vault);

        $controller->index(Request::create('/'), 'eng');

        self::assertInstanceOf(ListPage::class, $this->twig->context['page']);
        self::assertSame(['Operations'], array_column($this->twig->context['items'], 'title'));
        self::assertSame(2, $this->twig->context['items'][0]['pages']);
        self::assertSame(['wiki-trash-restore', 'wiki-trash-purge'], array_map(static fn ($a) => $a->attributes['data-testid'], $this->twig->context['items'][0]['actions']));

        // Without Purge: Restore only.
        $this->controller(decide: static fn (WikiAction $a): bool => $a !== WikiAction::Purge)->index(Request::create('/'), 'eng');
        self::assertCount(1, $this->twig->context['items'][0]['actions']);

        $this->assertThrows(AccessDeniedHttpException::class, fn (): Response => $this->controller(decide: static fn (WikiAction $a): bool => $a !== WikiAction::Delete)->index(Request::create('/'), 'eng'));
    }

    public function testTheListRowsCarryThePathThePersonAndTheInstants(): void
    {
        $this->trash->delete($this->run, new TestUser('u-7'));
        $this->trash->delete($this->vault);

        // Without the author label (the port is off): the person stays empty.
        $this->controller()->index(Request::create('/'), 'eng');
        self::assertSame(['', ''], array_column($this->twig->context['items'], 'deleted_by'));

        $this->controller(authors: true)->index(Request::create('/'), 'eng');
        $items = array_column($this->twig->context['items'], null, 'title');
        self::assertSame('Operations', $items['Runbooks']['path']);
        self::assertSame('', $items['Vault']['path']);
        self::assertMatchesRegularExpression('/^Editor [0-9a-f]{4}$/', $items['Runbooks']['deleted_by']);
        self::assertSame('', $items['Vault']['deleted_by']);
        self::assertInstanceOf(DateTimeInterface::class, $items['Runbooks']['deleted_at']);
        self::assertSame($items['Runbooks']['deleted_at']->getTimestamp(), $items['Runbooks']['deleted_ts']);
        self::assertNotNull($items['Runbooks']['purge_on_at']);
        // No filters: the browser sorts the whole list.
        self::assertTrue($this->twig->context['page']->table->clientSort);
        self::assertNull($this->twig->context['page']->filters);
    }

    public function testWithRealNamesShownPeopleAreOfferedByNameAndMeToo(): void
    {
        $this->trash->delete($this->ops, new TestUser('u-1'));
        $this->trash->delete($this->vault, new TestUser('user-1'));
        $directory = new class implements WikiUserDirectoryInterface {
            public function find(string $id): object
            {
                return new class($id) implements UserInterface {
                    public function __construct(private readonly string $id)
                    {
                    }

                    public function getId(): string
                    {
                        return $this->id;
                    }

                    public function getDisplayName(): string
                    {
                        return 'Ann Lee';
                    }

                    public function getUserIdentifier(): string
                    {
                        return 'q7@wiki.local';
                    }

                    /** @return list<string> */
                    public function getRoles(): array
                    {
                        return [];
                    }

                    public function eraseCredentials(): void
                    {
                    }
                };
            }
        };
        $label = new WikiAuthorLabel('test-secret', true, null, new WikiUsers('id', $directory));
        self::assertTrue($label->showsNames());
        $this->controller(translator: true, filters: true, label: $label)->index(Request::create('/'), 'eng');

        $choices = $this->twig->context['page']->filters->children['deleted_by']->vars['choices'];
        $labels  = array_map(static fn ($c): string => $c->label, $choices);
        sort($labels);
        self::assertSame(['Ann Lee', 'translated wiki.trash.filter.me'], $labels);
    }

    public function testWithoutFiltersAnEmptySecretStillRendersTheTrash(): void
    {
        $this->trash->delete($this->ops, new TestUser('u-1'));
        $this->controller(label: new WikiAuthorLabel(''))->index(Request::create('/'), 'eng');

        self::assertSame(['Operations'], array_column($this->twig->context['items'], 'title'));
        self::assertSame('', $this->twig->context['items'][0]['deleted_by']);
    }

    public function testTheFilterKeyNeedsASecret(): void
    {
        $this->assertThrows(LogicException::class, static fn (): string => (new WikiAuthorLabel(''))->filterKey('s', 'u'));
    }

    public function testAnUnusableStoredIdIsNoPerson(): void
    {
        $this->trash->delete($this->vault, new TestUser(' padded '));
        $this->controller(authors: true)->index(Request::create('/'), 'eng');
        self::assertSame('', $this->twig->context['items'][0]['deleted_by']);
    }

    public function testTheFiltersNarrowSortAndPageTheTrashOnTheServer(): void
    {
        $this->trash->delete($this->ops, new TestUser('u-1'));
        $this->trash->delete($this->vault, new TestUser('u-2'));
        $this->trash->delete($this->page('solo', 'Solo'));
        $controller = $this->controller(filters: true, authors: true);

        $controller->index(Request::create('/'), 'eng');
        $page = $this->twig->context['page'];
        self::assertInstanceOf(FormView::class, $page->filters);
        self::assertFalse($page->table->clientSort);
        self::assertCount(3, $this->twig->context['items']);
        self::assertSame(25, $page->pagination?->perPage);
        // ZIG-2: names hidden (the default): only "Deleted by me", never a grouping of other people across pages.
        $people = $page->filters->children['deleted_by']->vars['choices'];
        self::assertCount(1, $people);
        self::assertSame('wiki.trash.filter.me', $people[0]->label);
        $key = $people[0]->value;
        // ZIG-1: a keyed key, not a recomputable hash of space and user id, and not the same in another space.
        self::assertNotSame(substr(hash('sha256', $this->space->getId() . '|user-1'), 0, 16), $key);
        self::assertSame($key, (new WikiAuthorLabel('test-secret'))->filterKey($this->space->getId(), 'user-1'));
        self::assertNotSame($key, (new WikiAuthorLabel('test-secret'))->filterKey('other-space', 'user-1'));
        self::assertNotSame($key, (new WikiAuthorLabel('other-secret'))->filterKey($this->space->getId(), 'user-1'));

        // The current user (user-1) deleted nothing here: the filter empties the list.
        $controller->index(Request::create('/', 'GET', ['deleted_by' => $key]), 'eng');
        self::assertCount(0, $this->twig->context['items']);

        // An unknown key narrows nothing (the form is invalid); sort by title, page size 10.
        $controller->index(Request::create('/', 'GET', ['deleted_by' => 'nope', 'sort' => 'title', 'dir' => 'asc', 'per_page' => '10']), 'eng');
        self::assertSame(['Operations', 'Solo', 'Vault'], array_column($this->twig->context['items'], 'title'));
        // ZIG-8: the page size is read even when the person is not valid.
        self::assertSame(10, $this->twig->context['page']->pagination?->perPage);

        $controller->index(Request::create('/', 'GET', ['sort' => 'purge_on', 'dir' => 'desc', 'per_page' => '10', 'page' => '2']), 'eng');
        self::assertSame(10, $this->twig->context['page']->pagination?->perPage);
        self::assertSame(1, $this->twig->context['page']->pagination?->page);
        self::assertCount(3, $this->twig->context['items']);
    }

    public function testRestoreBringsTheDeletionBackAndShowsThePage(): void
    {
        $batch      = $this->trash->delete($this->ops);
        $controller = $this->controller();

        $this->assertThrows(AccessDeniedHttpException::class, fn (): RedirectResponse => $controller->restore($this->post('wrong'), 'eng', $batch));
        $response = $controller->restore($this->post('wiki_trash_restore_' . $batch), 'eng', $batch);

        self::assertSame('/nowo_wiki_page_view?spaceSlug=eng&pageSlug=ops', $response->getTargetUrl());
        self::assertFalse($this->ops->isArchived() || $this->run->isArchived());
        self::assertSame(['wiki.trash.restored', ['%title%' => 'Operations']], $this->flash());

        // Gone from the trash (and any unknown or malformed id): 404.
        $this->assertThrows(NotFoundHttpException::class, fn (): RedirectResponse => $controller->restore($this->post('wiki_trash_restore_' . $batch), 'eng', $batch));
        $this->assertThrows(NotFoundHttpException::class, fn (): RedirectResponse => $controller->restore($this->post('x'), 'eng', 'not-a-uuid'));
    }

    public function testARestoreTheQuotaRefusesLeavesThePagesInTheTrash(): void
    {
        $batch = $this->trash->delete($this->ops);
        $seen  = [];

        $response = $this->controller(quota: $this->refusingQuota($seen))->restore($this->post('wiki_trash_restore_' . $batch), 'eng', $batch);

        self::assertSame('/nowo_wiki_space_trash?spaceSlug=eng', $response->getTargetUrl());
        self::assertSame(['Plan limit reached.'], $this->errors());
        self::assertTrue($this->ops->isArchived());
        self::assertSame(WikiQuotaCheckEvent::TRASH_RESTORE, $seen[0]->action);
        self::assertSame(2, $seen[0]->count);
        self::assertSame($this->ops, $seen[0]->page);
    }

    public function testWithoutAPageViewRouteRestoreGoesBackToTheTrash(): void
    {
        $batch = $this->trash->delete($this->ops);

        $response = $this->controller(routes: ['space_trash' => ['path' => '/t', 'name' => 'nowo_wiki_space_trash']])
            ->restore($this->post('wiki_trash_restore_' . $batch), 'eng', $batch);

        self::assertStringStartsWith('/nowo_wiki_space_trash', $response->getTargetUrl());
    }

    public function testPurgeAsksASecondConfirmationThenDeletesForGood(): void
    {
        $batch      = $this->trash->delete($this->vault);
        $controller = $this->controller(decide: fn (WikiAction $a, WikiSpace $s, ?WikiPage $p): bool => $p !== $this->plan);

        $controller->purge(Request::create('/'), 'eng', $batch);
        // Two pages, but only the readable one is named.
        self::assertSame(['Vault'], $this->twig->context['titles']);
        self::assertInstanceOf(ShowPage::class, $this->twig->context['page']);

        $this->assertThrows(AccessDeniedHttpException::class, fn (): Response => $controller->purge($this->post('wrong', 'POST'), 'eng', $batch));
        $response = $controller->purge($this->post('wiki_trash_purge_' . $batch), 'eng', $batch);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(['wiki.trash.purged', ['%title%' => 'Vault', '%count%' => 2]], $this->flash());
        $this->em->clear();
        self::assertNull($this->em->find(WikiPage::class, $this->vault->getId()));

        $ops = $this->em->find(WikiPage::class, $this->ops->getId());
        self::assertInstanceOf(WikiPage::class, $ops);
        $other = $this->trash->delete($ops);
        $this->assertThrows(AccessDeniedHttpException::class, fn (): Response => $this->controller(decide: static fn (WikiAction $a): bool => $a !== WikiAction::Purge)->purge(Request::create('/'), 'eng', $other));
    }

    public function testHiddenPagesAreNotCountedAndNeedAManagerToBePurged(): void
    {
        $batch = $this->trash->delete($this->vault);
        // Plan (under Vault) is hidden from this user, who is not a space manager.
        $decide = fn (WikiAction $a, WikiSpace $s, ?WikiPage $p): bool => $p !== $this->plan && $a !== WikiAction::Manage;

        $this->controller(decide: $decide)->index(Request::create('/'), 'eng');
        self::assertSame(1, $this->twig->context['items'][0]['pages']);

        foreach (['GET', 'POST'] as $method) {
            $controller = $this->controller(decide: $decide);
            $response   = $controller->purge($this->post('wiki_trash_purge_' . $batch, $method), 'eng', $batch);
            self::assertInstanceOf(RedirectResponse::class, $response);
            /** @var RequestStack $stack */
            $stack = $this->container->get('request_stack');
            /** @var FlashBagAwareSessionInterface $session */
            $session = $stack->getSession();
            $message = $session->getFlashBag()->get('warning')[0] ?? null;
            self::assertInstanceOf(TranslatableMessage::class, $message);
            self::assertSame('wiki.trash.purge_hidden', $message->getMessage());
        }
        self::assertTrue($this->vault->isArchived());
    }

    public function testWithoutTheTrashOrAUserNothingIsReachable(): void
    {
        $this->assertThrows(NotFoundHttpException::class, fn (): Response => $this->controller(enabled: false)->index(Request::create('/'), 'eng'));
        $this->assertThrows(AccessDeniedHttpException::class, fn (): Response => $this->controller(user: false)->index(Request::create('/'), 'eng'));
        $this->assertThrows(AccessDeniedHttpException::class, fn (): Response => $this->controller(guard: new WikiTokenGuard(new RequestStack([new Request()])))->index(Request::create('/'), 'eng'));
        $this->assertThrows(AccessDeniedHttpException::class, fn (): Response => $this->controller(canArchive: false)->index(Request::create('/'), 'eng'));
    }

    public function testFlashesAreTranslatedWithATranslator(): void
    {
        $this->controller(translator: true)->delete($this->post(WikiTrashController::deleteTokenId($this->ops)), 'eng', 'ops');

        /** @var RequestStack $stack */
        $stack = $this->container->get('request_stack');
        /** @var FlashBagAwareSessionInterface $session */
        $session = $stack->getSession();
        self::assertSame(['translated wiki.trash.deleted'], $session->getFlashBag()->get('success'));
    }

    private function page(string $slug, string $title, ?WikiPage $parent = null): WikiPage
    {
        $page = new WikiPage($this->space, $slug, $title, $parent);
        $this->em->persist($page);
        $this->em->flush();

        return $page;
    }

    private function post(string $tokenId, string $method = 'POST'): Request
    {
        return Request::create('/', $method, ['_token' => WikiControllerContainerBuilder::csrfToken($this->container, $tokenId)]);
    }

    /**
     * 1.21: a quota gate whose listener refuses every check, recording the events.
     *
     * @param list<WikiQuotaCheckEvent> $seen
     */
    private function refusingQuota(array &$seen): WikiQuotaGate
    {
        $events = new EventDispatcher();
        $events->addListener(WikiEvents::QUOTA_CHECK, static function (WikiQuotaCheckEvent $event) use (&$seen): void {
            $seen[] = $event;
            $event->deny('Plan limit reached.');
        });

        return new WikiQuotaGate($events);
    }

    /**
     * @return list<mixed>
     */
    private function errors(): array
    {
        /** @var RequestStack $stack */
        $stack = $this->container->get('request_stack');
        /** @var FlashBagAwareSessionInterface $session */
        $session = $stack->getSession();

        return $session->getFlashBag()->get('error');
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function flash(): array
    {
        /** @var RequestStack $stack */
        $stack = $this->container->get('request_stack');
        /** @var FlashBagAwareSessionInterface $session */
        $session = $stack->getSession();
        $message = $session->getFlashBag()->get('success')[0] ?? null;
        self::assertInstanceOf(TranslatableMessage::class, $message);

        return [$message->getMessage(), $message->getParameters()];
    }

    /**
     * @param callable(): mixed $call
     * @param class-string<Throwable> $expected
     */
    private function assertThrows(string $expected, callable $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            self::assertInstanceOf($expected, $e);

            return;
        }
        self::fail('Expected ' . $expected . '.');
    }

    /**
     * @param (Closure(WikiAction, WikiSpace, ?WikiPage): bool)|null $decide
     * @param array<string, array{path: string, name: string}>|null $routes
     */
    private function controller(bool $enabled = true, bool $user = true, ?WikiTokenGuard $guard = null, ?Closure $decide = null, bool $canArchive = true, ?array $routes = null, bool $translator = false, ?WikiQuotaGate $quota = null, bool $filters = false, bool $authors = false, bool $showNames = false, ?WikiAuthorLabel $label = null): WikiTrashController
    {
        $roles = $this->createStub(WikiAccessCheckerInterface::class);
        $roles->method('canArchive')->willReturn($canArchive);
        $routes ??= PageFixtures::routes() + [
            'space_trash'   => ['path' => '/t', 'name' => 'nowo_wiki_space_trash'],
            'trash_restore' => ['path' => '/r', 'name' => 'nowo_wiki_trash_restore'],
            'trash_purge'   => ['path' => '/p', 'name' => 'nowo_wiki_trash_purge'],
        ];

        $controller = new WikiTrashController(
            new WikiSpaceGuard(new FixedSpaceLocator($this->space), new CallbackSpaceAccessChecker($decide ?? static fn (): bool => true)),
            new DoctrineOrmWikiPageRepository($this->em),
            $roles,
            new WikiPageFactory(PageFixtures::urlGenerator(), $routes, new WikiPages()),
            new WikiPages(),
            $routes,
            $enabled ? $this->trash : null,
            $guard,
            $translator ? new class implements TranslatorInterface {
                public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
                {
                    return 'translated ' . $id;
                }

                public function getLocale(): string
                {
                    return 'en';
                }
            } : null,
            $quota,
            $label ?? ($authors ? new WikiAuthorLabel('test-secret', $showNames) : null),
            $filters,
        );
        $this->container = WikiControllerContainerBuilder::bind($controller, $user ? new TestUser() : null, ['twig' => $this->twig]);
        $this->container->set('router', PageFixtures::urlGenerator());

        return $controller;
    }
}
