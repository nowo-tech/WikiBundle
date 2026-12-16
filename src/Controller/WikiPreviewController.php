<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Controller;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Preview\WikiPagePreview;
use Nowo\WikiBundle\Preview\WikiPagePreviewService;
use Nowo\WikiBundle\Preview\WikiPersonCardProviderInterface;
use Nowo\WikiBundle\Preview\WikiPersonCards;
use Nowo\WikiBundle\Routing\WikiRouteLoader;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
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

use function in_array;
use function max;
use function str_contains;
use function strtolower;
use function time;

/**
 * 2.12.0 (`preview.enabled`): the two internal JSON endpoints of the hover preview (session-authenticated UI endpoints,
 * not versioned), asked from a page of the wiki `{spaceSlug}`:
 *
 * | Route key / name | Path | Answer |
 * |---|---|---|
 * | `page_preview` / `nowo_wiki_page_preview` | `GET …/spaces/{spaceSlug}/preview/{pageId}` | `{id, title, space, excerpt, updated_at}` |
 * | `person_preview` / `nowo_wiki_person_preview` | `GET …/spaces/{spaceSlug}/preview/people/{handle}` | `{name, subtitle, avatar_url, url}` |
 *
 * Both answer 404 while the feature is off, then ask, in order: a firewall-trusted user (403), the same origin (403 for a
 * cross-site `Sec-Fetch-Site` or a foreign `Origin`), `Accept: application/json` (406) and the per-user rate limiter
 * (429 with `Retry-After`). Whatever is not shown — a missing page, a page the person may not read, an archived or
 * trashed page, a page of another tenant, an id that is not a page id, a missing or unreadable wiki, an unknown or
 * hidden person — gets **the same** answer: status 404, body {@see self::NOT_FOUND}, the same headers. Every answer is
 * `Cache-Control: no-store, private`, `Vary: Cookie`. The rules are {@see WikiPagePreviewService}'s and the host's
 * {@see WikiPersonCardProviderInterface}. Stateless.
 */
final class WikiPreviewController extends AbstractController
{
    /** Headers of every answer. */
    public const HEADERS = ['Cache-Control' => 'no-store, private', 'Vary' => 'Cookie', 'X-Content-Type-Options' => 'nosniff'];

    /** The one body of "nothing to show". */
    public const NOT_FOUND = ['error' => 'not_found'];

    /** Prefix of the rate limiter key (per user). */
    public const LIMITER_KEY = 'nowo_wiki_preview:';

    /**
     * @param WikiSpaceGuard $spaceGuard resolves the wiki of the route
     * @param WikiPagePreviewService|null $previews the page previews (null: the feature is off, 404)
     * @param WikiPersonCards|null $people the person cards (null: the feature is off, 404)
     * @param RateLimiterFactory|null $rateLimiter per-user limiter (required with the feature)
     * @param WikiTokenGuard|null $tokenGuard ignores tokens of a firewall without security
     */
    public function __construct(
        private readonly WikiSpaceGuard $spaceGuard,
        private readonly ?WikiPagePreviewService $previews = null,
        private readonly ?WikiPersonCards $people = null,
        private readonly ?RateLimiterFactory $rateLimiter = null,
        private readonly ?WikiTokenGuard $tokenGuard = null,
    ) {
    }

    /**
     * The hover preview of a page.
     *
     * @throws NotFoundHttpException while the feature is off
     * @throws AccessDeniedHttpException without a trusted user or from another origin
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/preview/{pageId}', name: 'nowo_wiki_page_preview', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'pageId' => '[^/]{1,64}'], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'page_preview'], methods: ['GET'])]
    public function page(Request $request, string $spaceSlug, string $pageId): Response
    {
        $previews         = $this->previews ?? throw new NotFoundHttpException('Not found.');
        [$user, $refused] = $this->guard($request);
        if ($refused instanceof Response) {
            return $refused;
        }
        $preview = $previews->preview($user, $this->space($user, $spaceSlug), $pageId);

        return $preview instanceof WikiPagePreview ? new JsonResponse($preview->toArray(), Response::HTTP_OK, self::HEADERS) : self::notFound();
    }

    /**
     * The person card of a mention.
     *
     * @throws NotFoundHttpException while the feature is off
     * @throws AccessDeniedHttpException without a trusted user or from another origin
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/preview/people/{handle}', name: 'nowo_wiki_person_preview', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'handle' => '[^/]{1,64}'], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'person_preview'], methods: ['GET'])]
    public function person(Request $request, string $spaceSlug, string $handle): Response
    {
        $people           = $this->people ?? throw new NotFoundHttpException('Not found.');
        [$user, $refused] = $this->guard($request);
        if ($refused instanceof Response) {
            return $refused;
        }
        $space = $this->space($user, $spaceSlug);
        $card  = $space instanceof WikiSpace ? $people->card(WikiUserRefs::fromUser($user), $handle, WikiSnapshots::space($space)) : null;

        return $card !== null ? new JsonResponse($card, Response::HTTP_OK, self::HEADERS) : self::notFound();
    }

    /** The neutral answer of everything that is not shown. */
    public static function notFound(): JsonResponse
    {
        return new JsonResponse(self::NOT_FOUND, Response::HTTP_NOT_FOUND, self::HEADERS);
    }

    /**
     * The checks shared by both endpoints.
     *
     * @return array{0: UserInterface, 1: Response|null}
     */
    private function guard(Request $request): array
    {
        $user = $this->tokenGuard instanceof WikiTokenGuard && !$this->tokenGuard->isTokenTrusted() ? null : $this->getUser();
        if (!$user instanceof UserInterface) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        $site   = $request->headers->get('Sec-Fetch-Site');
        $origin = $request->headers->get('Origin');
        if (($site !== null && !in_array(strtolower($site), ['same-origin', 'none'], true)) || ($origin !== null && $origin !== $request->getSchemeAndHttpHost())) {
            throw new AccessDeniedHttpException('Cross-origin request refused.');
        }

        if (!str_contains(strtolower((string) $request->headers->get('Accept', '')), 'application/json')) {
            return [$user, new JsonResponse(['error' => 'not_acceptable'], Response::HTTP_NOT_ACCEPTABLE, self::HEADERS)];
        }

        $limit = $this->rateLimiter?->create(self::LIMITER_KEY . $user->getUserIdentifier())->consume();
        if ($limit instanceof RateLimit && !$limit->isAccepted()) {
            return [$user, new JsonResponse(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS, self::HEADERS + ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())])];
        }

        return [$user, null];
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
