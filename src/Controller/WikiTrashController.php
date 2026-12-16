<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Controller;

use DateTimeInterface;
use LogicException;
use Nowo\UiKitBundle\Listing\SortRequest;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\Pagination;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Entity\WikiTrashEntry;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Event\WikiQuotaCheckEvent;
use Nowo\WikiBundle\Form\WikiPostActionType;
use Nowo\WikiBundle\Form\WikiTrashFilterType;
use Nowo\WikiBundle\History\WikiAuthorLabel;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Routing\WikiRouteLoader;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Service\WikiPageArchivedException;
use Nowo\WikiBundle\Service\WikiQuotaGate;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Nowo\WikiBundle\Trash\WikiTrashSubTreeRefusedException;
use Nowo\WikiBundle\Trash\WikiTrashTakeRule;
use Nowo\WikiBundle\Ui\WikiPageFactory;
use Nowo\WikiBundle\Ui\WikiPages;
use Nowo\WikiBundle\User\WikiUserId;
use Nowo\WikiBundle\ValueObject\WikiStoredUserRef;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_filter;
use function array_map;
use function array_slice;
use function array_unshift;
use function array_values;
use function asort;
use function count;
use function implode;
use function in_array;
use function is_string;
use function max;
use function preg_match;

/**
 * The trash of a space (1.14, T065, `trash.enabled`): Delete on a page (POST + CSRF behind a confirm), the trash list
 * (Restore, Purge), the purge confirmation page and the purge itself (POST + CSRF behind a second confirm).
 *
 * Every action asks a firewall-trusted user and the role gate canArchive(). Delete and Restore ask
 * {@see WikiAction::Delete}, Purge {@see WikiAction::Purge}, both from the host's
 * `WikiSpaceAccessCheckerInterface` (the 1.x mapping: archive roles to delete, import / manage roles to purge, D-W5).
 * A page or deletion the user may not read (with every ancestor) answers 404, like a missing one. Without the trash
 * every route answers 404.
 */
final class WikiTrashController extends AbstractController
{
    use WikiCsrfTrait;

    /** Format of a batch id (UUID). */
    /** 2.6: rows per page of the filtered trash by default, and the parent levels shown under a title. */
    private const DEFAULT_PER_PAGE = 25;
    private const PATH_DEPTH       = 5;

    private const BATCH = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /**
     * @param array<string, array{path: string, name: string}> $routes the nowo_wiki routes
     */
    public function __construct(
        private readonly WikiSpaceGuard $spaceGuard,
        private readonly WikiPageRepositoryInterface $pageRepository,
        private readonly WikiAccessCheckerInterface $accessChecker,
        private readonly WikiPageFactory $pageFactory,
        private readonly WikiPages $pages,
        private readonly array $routes = [],
        private readonly ?WikiTrashService $trash = null,
        private readonly ?WikiTokenGuard $tokenGuard = null,
        private readonly ?TranslatorInterface $translator = null,
        private readonly ?WikiQuotaGate $quota = null,
        private readonly ?WikiAuthorLabel $authors = null,
        private readonly bool $filters = false,
    ) {
    }

    /** CSRF token id of the Delete form of a page. */
    public static function deleteTokenId(WikiPage $page): string
    {
        return 'wiki_delete_' . $page->getId();
    }

    /**
     * Moves the page and its sub-pages to the trash, then back to the space. 2.12.0 (audit ZLF-I-1): refused (an error
     * message, back to the page) when a sub-page is one the user may not see or delete.
     *
     * @throws NotFoundHttpException without the trash, or for a page that is missing, archived or not readable
     * @throws AccessDeniedHttpException without the rights or a valid token
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}/delete', name: 'nowo_wiki_page_delete', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageSlug' => WikiRouteLoader::PAGE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_delete'], methods: ['POST'])]
    public function delete(Request $request, string $spaceSlug, string $pageSlug): RedirectResponse
    {
        $trash = $this->requireTrash();
        $user  = $this->requireUser();
        $space = $this->spaceGuard->requireSpace($user, $spaceSlug);
        $page  = $this->pageRepository->findBySlug($space, $pageSlug);
        if (!$page instanceof WikiPage || $page->isArchived()) {
            throw new NotFoundHttpException('Page not found.');
        }
        $this->spaceGuard->requireReadablePage($user, $space, $page);
        $this->spaceGuard->requireGranted($user, WikiAction::Delete, $space, $page);
        if (!$this->isValidCsrf($request, self::deleteTokenId($page))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        try {
            // 2.12.0 (audit ZLF-I-1): every page of the deletion must be readable and deletable by the user.
            $trash->delete($page, $user, WikiTrashTakeRule::of($this->spaceGuard, $user, $space));
        } catch (WikiPageArchivedException) {
            // 1.41: another request put it in the trash meanwhile; the trash lists that deletion.
            throw new NotFoundHttpException('Page not found.');
        } catch (WikiTrashSubTreeRefusedException) {
            // The sub-page that blocks it is never named (it may be one the user cannot see).
            $this->flash('error', new TranslatableMessage('wiki.trash.delete_refused', ['%title%' => $page->getTitle()], WikiPages::DOMAIN));

            return isset($this->routes['page_view'])
                ? $this->redirectToRoute($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()])
                : $this->redirectToRoute($this->routes['space']['name'], ['spaceSlug' => $space->getSlug()]);
        }
        $this->flash('success', new TranslatableMessage('wiki.trash.deleted', ['%title%' => $page->getTitle()], WikiPages::DOMAIN));

        return $this->redirectToRoute($this->routes['space']['name'], ['spaceSlug' => $space->getSlug()]);
    }

    /**
     * The trash of the space: the deletions whose page the user may read, newest first.
     *
     * @throws NotFoundHttpException without the trash or a readable space
     * @throws AccessDeniedHttpException without {@see WikiAction::Delete} on the space
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/trash', name: 'nowo_wiki_space_trash', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'space_trash'], methods: ['GET'])]
    public function index(Request $request, string $spaceSlug): Response
    {
        $trash = $this->requireTrash();
        $user  = $this->requireUser();
        $space = $this->spaceGuard->requireSpace($user, $spaceSlug);
        $this->spaceGuard->requireGranted($user, WikiAction::Delete, $space);
        $purge = $this->spaceGuard->isGranted($user, WikiAction::Purge, $space);

        $rows      = [];
        $deletedBy = [];
        foreach ($trash->roots($space) as $root) {
            $page = $root->getPage();
            if (!$this->spaceGuard->isPageReadable($user, $space, $page)) {
                continue;
            }
            $person = $this->personOf($root, $space);
            $rows[] = [
                'title'   => $page->getTitle(),
                'path'    => $this->pathOf($page),
                'deleted' => $root->getDeletedAt(),
                // 2.4: the space's retention (the resolver's answer, asked now).
                'purge_on' => $trash->purgeDate($space, $root->getDeletedAt()),
                // DO-I2: only the pages the user may read are counted.
                'pages'      => count(array_filter($trash->batch($space, $root->getBatchId()), fn (WikiTrashEntry $entry): bool => $this->spaceGuard->isPageReadable($user, $space, $entry->getPage()))),
                'deleted_by' => $person['label'],
                'restore'    => $this->postForm('wiki_trash_restore_' . $root->getBatchId()),
                'purge'      => $purge && $this->spaceGuard->isGranted($user, WikiAction::Purge, $space, $page),
                'batch'      => $root->getBatchId(),
                'person'     => $person['key'],
            ];
            // ZIG-2: a person is offered by name only when the name is a real one; an opaque "Editor xxxx" differs per page,
            // so listing it would let the filter group a person's deletions across pages.
            if ($person['key'] !== '' && $person['named']) {
                $deletedBy[$person['key']] ??= $person['label'];
            }
        }
        $retention = $trash->retentionDaysOf($space);
        // 2.6 (trash.filters): who deleted it and the page size, sorted and paged here; else the whole list sorts in the browser.
        if (!$this->filters) {
            return $this->renderWikiPage('trash', $this->view($space, $rows, $retention));
        }
        asort($deletedBy);
        // Names hidden: only "Deleted by me" (the key of the current user), never a grouping of other people.
        $mine = WikiUserId::of($user);
        if ($this->authors instanceof WikiAuthorLabel && $mine !== null && WikiStoredUserRef::isValid($mine)) {
            $meKey             = $this->authors->filterKey($space->getId(), $mine);
            $deletedBy[$meKey] = $this->translator instanceof TranslatorInterface ? $this->translator->trans('wiki.trash.filter.me', [], WikiPages::DOMAIN) : 'wiki.trash.filter.me';
        }
        $form = $this->container->get('form.factory')->createNamed('', WikiTrashFilterType::class, null, ['deleted_by_choices' => $deletedBy]);
        $form->handleRequest($request);
        // ZIG-8: each filter is read on its own, so a bad person does not drop the page size.
        $who = $form->isSubmitted() && $form->get('deleted_by')->isValid() ? $form->get('deleted_by')->getData() : null;
        if (is_string($who) && $who !== '') {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['person'] === $who));
        }
        $size = $form->isSubmitted() && $form->get('per_page')->isValid() ? $form->get('per_page')->getData() : null;
        $size = in_array($size, WikiTrashFilterType::PER_PAGE, true) ? (int) $size : self::DEFAULT_PER_PAGE;
        $sort = SortRequest::fromRequest($request, ['title' => 'asc', 'pages' => 'desc', 'deleted_by' => 'asc', 'deleted' => 'desc', 'purge_on' => 'asc'], 'deleted', 'desc');
        $rows = $sort->sortRows($rows, [
            'deleted'  => static fn (array $row): int => $row['deleted']->getTimestamp(),
            'purge_on' => static fn (array $row): int => $row['purge_on']->getTimestamp(),
        ]);
        $pagination = Pagination::fromTotal(count($rows), max(1, $request->query->getInt('page', 1)), $size, WikiTrashFilterType::PER_PAGE, self::DEFAULT_PER_PAGE, $this->routes['space_trash']['name'], [], ['spaceSlug' => $space->getSlug()]);
        $rows       = array_slice($rows, ($pagination->page - 1) * $pagination->perPage, $pagination->perPage);

        return $this->renderWikiPage('trash', $this->view($space, $rows, $retention, $form->createView(), $pagination, $sort));
    }

    /**
     * @param list<array{title: string, deleted: DateTimeInterface, pages: int, restore: FormView, purge: bool, batch: string, purge_on: DateTimeInterface, path: string, deleted_by: string, person: string}> $rows
     *
     * @return array{page: ListPage, items: list<array<string, mixed>>}
     */
    private function view(WikiSpace $space, array $rows, int $retention, ?FormView $filters = null, ?Pagination $pagination = null, ?SortRequest $sort = null): array
    {
        /* @var list<array{title: string, deleted: DateTimeInterface, pages: int, restore: FormView, purge: bool, batch: string, purge_on?: DateTimeInterface|null, path?: string, deleted_by?: string}> $rows */
        return $this->pageFactory->trash($space, $rows, $retention, $filters, $pagination, $sort);
    }

    /**
     * 2.6: who deleted a batch, as the history names an author (the same opaque per-page label, or the real name with
     * `history.show_names`), whether that is a real name, and a keyed opaque key of the space for the filter (ZIG-1).
     * Empty when not recorded.
     *
     * @return array{label: string, key: string, named: bool}
     */
    private function personOf(WikiTrashEntry $root, WikiSpace $space): array
    {
        $id = $root->getDeletedBy();
        if ($id === null || !$this->authors instanceof WikiAuthorLabel || !WikiStoredUserRef::isValid($id)) {
            return ['label' => '', 'key' => '', 'named' => false];
        }
        // ZIG-9: the filter key (and so the secret it needs) only with trash.filters; a host without a kernel.secret still
        // gets its trash, with an empty "Deleted by" cell.
        try {
            $author = $this->authors->present(new WikiStoredUserRef($id), $root->getPage());
        } catch (LogicException) {
            return ['label' => '', 'key' => '', 'named' => false];
        }

        return ['label' => $author['name'], 'key' => $this->filters ? $this->authors->filterKey($space->getId(), $id) : '', 'named' => $author['named']];
    }

    /**
     * 2.6: the parent trail of a trashed page ("Guides / Setup"), nearest last. The page is listed only when the user
     * may read it and every page above it ({@see WikiSpaceGuard::isPageReadable()}), so the trail names readable pages only.
     */
    private function pathOf(WikiPage $page): string
    {
        $titles = [];
        for ($parent = $page->getParent(), $depth = 0; $parent instanceof WikiPage && $depth < self::PATH_DEPTH; $parent = $parent->getParent(), ++$depth) {
            array_unshift($titles, $parent->getTitle());
        }

        return implode(' / ', $titles);
    }

    /**
     * Restores a deletion (the page and its sub-pages), then shows the page.
     *
     * @throws NotFoundHttpException without the trash, or for a deletion that is missing or not readable
     * @throws AccessDeniedHttpException without the rights or a valid token
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/trash/{batchId}/restore', name: 'nowo_wiki_trash_restore', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'batchId' => '[0-9a-f-]{36}'], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'trash_restore'], methods: ['POST'])]
    public function restore(Request $request, string $spaceSlug, string $batchId): RedirectResponse
    {
        $trash = $this->requireTrash();
        $user  = $this->requireUser();
        $space = $this->spaceGuard->requireSpace($user, $spaceSlug);
        $root  = $this->requireBatch($trash, $user, $space, $batchId);
        $this->spaceGuard->requireGranted($user, WikiAction::Delete, $space, $root->getPage());
        if (!$this->isValidCsrf($request, 'wiki_trash_restore_' . $batchId)) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        // 1.21: the pages come back, so the host may refuse them (plan limits).
        $refusal = $this->quota?->refusal(WikiQuotaCheckEvent::TRASH_RESTORE, $user, $space, max(1, count($trash->batch($space, $batchId))), 0, $root->getPage());
        if ($refusal !== null) {
            $this->addFlash('error', $refusal);

            return $this->redirectToRoute($this->routes['space_trash']['name'], ['spaceSlug' => $space->getSlug()]);
        }

        $page = $trash->restore($space, $batchId, $user);
        $this->flash('success', new TranslatableMessage('wiki.trash.restored', ['%title%' => $root->getPage()->getTitle()], WikiPages::DOMAIN));

        return $page instanceof WikiPage && isset($this->routes['page_view'])
            ? $this->redirectToRoute($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $page->getSlug()])
            : $this->redirectToRoute($this->routes['space_trash']['name'], ['spaceSlug' => $space->getSlug()]);
    }

    /**
     * GET: the second confirmation of a purge (what goes for good). POST: purges the deletion, then back to the trash.
     *
     * @throws NotFoundHttpException without the trash, or for a deletion that is missing or not readable
     * @throws AccessDeniedHttpException without {@see WikiAction::Purge} or a valid token
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/trash/{batchId}/purge', name: 'nowo_wiki_trash_purge', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'batchId' => '[0-9a-f-]{36}'], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'trash_purge'], methods: ['GET', 'POST'])]
    public function purge(Request $request, string $spaceSlug, string $batchId): Response
    {
        $trash = $this->requireTrash();
        $user  = $this->requireUser();
        $space = $this->spaceGuard->requireSpace($user, $spaceSlug);
        $root  = $this->requireBatch($trash, $user, $space, $batchId);
        $this->spaceGuard->requireGranted($user, WikiAction::Purge, $space, $root->getPage());
        $tokenId = 'wiki_trash_purge_' . $batchId;
        $batch   = $trash->batch($space, $batchId);
        $titles  = array_values(array_map(
            static fn (WikiTrashEntry $entry): string => $entry->getPage()->getTitle(),
            array_filter($batch, fn (WikiTrashEntry $entry): bool => $this->spaceGuard->isPageReadable($user, $space, $entry->getPage())),
        ));
        // DO-I1: a purge is irreversible; pages the user cannot see may only be purged by a space manager.
        if (count($titles) < count($batch) && !$this->spaceGuard->isGranted($user, WikiAction::Manage, $space)) {
            $this->flash('warning', new TranslatableMessage('wiki.trash.purge_hidden', [], WikiPages::DOMAIN));

            return $this->redirectToRoute($this->routes['space_trash']['name'], ['spaceSlug' => $space->getSlug()]);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isValidCsrf($request, $tokenId)) {
                throw new AccessDeniedHttpException('Invalid CSRF token.');
            }
            $count = $trash->purge($space, $batchId, $user);
            $this->flash('success', new TranslatableMessage('wiki.trash.purged', ['%title%' => $root->getPage()->getTitle(), '%count%' => $count], WikiPages::DOMAIN));

            return $this->redirectToRoute($this->routes['space_trash']['name'], ['spaceSlug' => $space->getSlug()]);
        }

        // Titles of pages the user may not read are not shown (a space manager purging them sees them counted).
        return $this->renderWikiPage('trash_purge', [
            'page'   => $this->pageFactory->trashPurge($space, $batchId, $root->getPage()->getTitle(), count($batch), $this->postForm($tokenId)),
            'titles' => $titles,
        ]);
    }

    private function requireTrash(): WikiTrashService
    {
        if (!$this->trash instanceof WikiTrashService) {
            throw new NotFoundHttpException('Not found.');
        }

        return $this->trash;
    }

    private function requireUser(): UserInterface
    {
        $user = $this->tokenGuard instanceof WikiTokenGuard && !$this->tokenGuard->isTokenTrusted() ? null : $this->getUser();
        if (!$user instanceof UserInterface || !$this->accessChecker->canArchive($user)) {
            throw new AccessDeniedHttpException('Access denied.');
        }

        return $user;
    }

    /**
     * The root entry of a deletion of the space whose page the user may read.
     *
     * @throws NotFoundHttpException otherwise
     */
    private function requireBatch(WikiTrashService $trash, UserInterface $user, WikiSpace $space, string $batchId): WikiTrashEntry
    {
        $root = preg_match(self::BATCH, $batchId) === 1 ? ($trash->batch($space, $batchId)[0] ?? null) : null;
        if (!$root instanceof WikiTrashEntry || !$this->spaceGuard->isPageReadable($user, $space, $root->getPage())) {
            throw new NotFoundHttpException('Not found.');
        }

        return $root;
    }

    private function postForm(string $tokenId): FormView
    {
        return $this->container->get('form.factory')->createNamed('', WikiPostActionType::class, null, ['csrf_token_id' => $tokenId])->createView();
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function renderWikiPage(string $page, array $vars): Response
    {
        return new Response($this->renderView($this->pages->template($page), $this->pages->context($vars)));
    }

    private function flash(string $type, TranslatableMessage $message): void
    {
        $this->addFlash($type, $this->translator instanceof TranslatorInterface ? $message->trans($this->translator) : $message);
    }
}
