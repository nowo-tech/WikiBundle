<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Controller;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Routing\WikiRouteLoader;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Trash\WikiTrashService;
use Nowo\WikiBundle\Tree\WikiLazyBranch;
use Nowo\WikiBundle\Tree\WikiLazyTreeUi;
use Nowo\WikiBundle\Tree\WikiTreeLazyLoader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function in_array;
use function is_string;
use function max;
use function preg_match;
use function str_contains;
use function strtolower;
use function time;

/**
 * 2.19 (WK-LAZY-TREE, `tree.lazy`): `GET …/spaces/{spaceSlug}/tree/children?parent=<uuid>` (route key
 * `space_tree_children`), the children of one row of the page tree for UiKit's lazy nodes (>= 2.89, docs/USAGE.md
 * "Tree: lazy children").
 *
 * - 200: a **bare JSON array** of at most min(500, `pagination.max_tree_pages`) rows (camelCase,
 *   {@see WikiLazyTreeUi::row()}); when readable children are left out the last row is "more" (a link to the parent
 *   page, which lists every readable child). An empty array is a readable parent with no readable child: the same as a
 *   leaf, so hidden children are never told.
 * - 404 with one body ({@see self::NOT_FOUND}) for every refusal: the space cannot be viewed, or `parent` is missing,
 *   malformed, archived, trashed, in another space, in a parent cycle or unreadable with any ancestor
 *   ({@see WikiTreeLazyLoader::children()}).
 * - 403 without a trusted user or from another origin, 406 without `Accept: application/json`, 429 with `Retry-After`
 *   past `tree.children_rate_limiter` (UiKit shows its Retry row).
 *
 * Every answer is `Cache-Control: no-store, private`, `Vary: Cookie`. Read-only (no unit, no lock). Stateless.
 */
final class WikiTreeChildrenController extends AbstractController
{
    /** Headers of every answer. */
    public const HEADERS = ['Cache-Control' => 'no-store, private', 'Vary' => 'Cookie', 'X-Content-Type-Options' => 'nosniff'];

    /** The one body of every refusal. */
    public const NOT_FOUND = ['error' => 'not_found'];

    /** Prefix of the rate limiter key (per user). */
    public const LIMITER_KEY = 'nowo_wiki_tree_children:';

    /** A page id (lowercase UUID). */
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /**
     * @param array<string, array{path: string, name: string}> $routes the configured routes
     * @param bool $contextMenu `tree.context_menu`: rows carry the menu key for people who have one
     * @param bool $movable whether the tree moves pages (the page mover exists)
     * @param bool $allowUnauthenticated `security.allow_unauthenticated`: the list role gate is not asked (as the pages)
     */
    public function __construct(
        private readonly WikiSpaceGuard $spaceGuard,
        private readonly WikiAccessCheckerInterface $accessChecker,
        private readonly array $routes,
        private readonly ?WikiTreeLazyLoader $loader = null,
        private readonly ?WikiLazyTreeUi $ui = null,
        private readonly ?RateLimiterFactory $rateLimiter = null,
        private readonly ?TranslatorInterface $translator = null,
        private readonly bool $contextMenu = false,
        private readonly bool $movable = false,
        private readonly ?WikiTrashService $trash = null,
        private readonly ?WikiTokenGuard $tokenGuard = null,
        private readonly bool $allowUnauthenticated = false,
    ) {
    }

    /**
     * The readable children of a readable row.
     *
     * @throws NotFoundHttpException while the lazy tree is off
     * @throws AccessDeniedHttpException without a trusted user or from another origin
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/tree/children', name: 'nowo_wiki_space_tree_children', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'space_tree_children'], methods: ['GET'])]
    public function children(Request $request, string $spaceSlug): JsonResponse
    {
        $loader = $this->loader ?? throw new NotFoundHttpException('Not found.');
        $ui     = $this->ui ?? throw new NotFoundHttpException('Not found.');
        $user   = $this->tokenGuard instanceof WikiTokenGuard && !$this->tokenGuard->isTokenTrusted() ? null : $this->getUser();
        if (!$user instanceof UserInterface) {
            throw new AccessDeniedHttpException('Authentication required.');
        }
        $site   = $request->headers->get('Sec-Fetch-Site');
        $origin = $request->headers->get('Origin');
        if (($site !== null && !in_array(strtolower($site), ['same-origin', 'none'], true)) || ($origin !== null && $origin !== $request->getSchemeAndHttpHost())) {
            throw new AccessDeniedHttpException('Cross-origin request refused.');
        }
        if (!str_contains(strtolower((string) $request->headers->get('Accept', '')), 'application/json')) {
            return new JsonResponse(['error' => 'not_acceptable'], Response::HTTP_NOT_ACCEPTABLE, self::HEADERS);
        }
        $limit = $this->rateLimiter?->create(self::LIMITER_KEY . $user->getUserIdentifier())->consume();
        if ($limit instanceof RateLimit && !$limit->isAccepted()) {
            return new JsonResponse(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS, self::HEADERS + ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
        }
        $parentId = $request->query->all()['parent'] ?? null;
        $space    = $this->space($user, $spaceSlug);
        if (!$space instanceof WikiSpace || !is_string($parentId) || preg_match(self::UUID, $parentId) !== 1 || (!$this->allowUnauthenticated && !$this->accessChecker->canList($user))) {
            return self::notFound();
        }
        $branch = $loader->children($user, $space, $parentId);
        if (!$branch instanceof WikiLazyBranch) {
            return self::notFound();
        }

        return new JsonResponse($this->rows($user, $space, $branch, $ui), Response::HTTP_OK, self::HEADERS);
    }

    /** The neutral answer of every refusal. */
    public static function notFound(): JsonResponse
    {
        return new JsonResponse(self::NOT_FOUND, Response::HTTP_NOT_FOUND, self::HEADERS);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(UserInterface $user, WikiSpace $space, WikiLazyBranch $branch, WikiLazyTreeUi $ui): array
    {
        $movable = $this->movable && $this->accessChecker->canEdit($user) && $this->spaceGuard->isGranted($user, WikiAction::Edit, $space);
        $menu    = $this->hasMenu($user, $space);
        $edit    = [];
        $rows    = [];
        $view    = fn (string $slug): string => $this->generateUrl($this->routes['page_view']['name'], ['spaceSlug' => $space->getSlug(), 'pageSlug' => $slug]);
        foreach ($branch->children as $page) {
            $has    = isset($branch->parents[$page->getId()]);
            $rows[] = $ui->row($user, $space, $page, $branch->parent, $branch->level, $has, $view($page->getSlug()), $has ? $this->generateUrl($this->routes['space_tree_children']['name'], ['spaceSlug' => $space->getSlug(), 'parent' => $page->getId()]) : null, $movable, $menu, $edit);
        }
        if ($branch->more) {
            $label  = $this->translator?->trans('wiki.tree.more_pages', [], 'NowoWikiBundle') ?? 'More pages…';
            $rows[] = $ui->moreRow($branch->parent, $label, $view($branch->parent->getSlug()));
        }

        return $rows;
    }

    /**
     * Whether the person gets the tree menu on the rows (the rule of the page view's tree menu: Rename, Archive or
     * Delete on the space).
     */
    private function hasMenu(UserInterface $user, WikiSpace $space): bool
    {
        if (!$this->contextMenu) {
            return false;
        }
        $edit    = $this->accessChecker->canEdit($user) && $this->spaceGuard->isGranted($user, WikiAction::Edit, $space);
        $archive = isset($this->routes['page_archive'], $this->routes['page_unarchive']) && $this->accessChecker->canArchive($user)
            && $this->spaceGuard->isGranted($user, WikiAction::Archive, $space);
        $delete = $this->trash instanceof WikiTrashService && $this->accessChecker->canArchive($user) && $this->spaceGuard->isGranted($user, WikiAction::Delete, $space);

        return $edit || $archive || $delete;
    }

    /**
     * The readable wiki of the slug, or null (missing and hidden read the same).
     */
    private function space(UserInterface $user, string $spaceSlug): ?WikiSpace
    {
        try {
            return $this->spaceGuard->requireSpace($user, $spaceSlug);
        } catch (NotFoundHttpException) {
            return null;
        }
    }
}
