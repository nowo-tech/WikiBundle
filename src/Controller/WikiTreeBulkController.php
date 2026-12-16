<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Controller;

use Doctrine\DBAL\Exception\RetryableException;
use JsonException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\TransactionDoctrine\ConflictCode;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Routing\WikiRouteLoader;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Transaction\WikiConflictAnswer;
use Nowo\WikiBundle\Tree\WikiTreeBulk;
use Nowo\WikiBundle\Tree\WikiTreeBulkAction;
use Nowo\WikiBundle\Tree\WikiTreeBulkRefusedException;
use Nowo\WikiBundle\Ui\WikiPages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_is_list;
use function array_keys;
use function array_map;
use function count;
use function is_array;
use function is_string;
use function json_decode;
use function max;
use function preg_match;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function time;

use const JSON_THROW_ON_ERROR;

/**
 * 2.12.0 (`tree.multi_select`): the bulk actions of the page tree, `POST …/spaces/{spaceSlug}/tree/bulk/{action}` with a
 * JSON body `{pages: [ids], _token, …}`:
 *
 * | Action | Extra body | Answer |
 * |---|---|---|
 * | `move` | `parent` (id, null: top level) | `{count, pages, message}` |
 * | `archive` | — | `{count, pages, message}` |
 * | `delete` | `preview: true` only counts | `{count, pages, message}` (the trash) |
 * | `export` | `format` (`notion`, else the default Markdown layout) | the ZIP archive |
 * | `parents` | — | `{parents: [{id, label, depth}], root}` (the "Move to…" choices) |
 *
 * Every request asks a firewall-trusted user (403), the same origin (403), the per-user rate limiter (429 with
 * `Retry-After`), a JSON body of at most {@see self::MAX_BODY} bytes (415 / 400; no more is read), the tree's CSRF token of the wiki ({@see WikiTreeController::csrfTokenId()}, 403) and 1 to
 * `tree.max_batch` page ids (400 / 422 `too_many`). The server never trusts the list: every id is read again
 * ({@see WikiTreeBulk}). All or nothing:
 *
 * - a page that is missing, archived, of another wiki or not readable: 404 `not_found`, **never named**;
 * - a page the person may read but not act on: 403 `forbidden` with `page` and `title` (the first such page);
 * - a delete whose sub-tree holds a page the person may not see or delete: 403 `forbidden_subtree` naming the selected
 *   page (never the sub-page);
 * - a move under a selected page: 422 `invalid_parent`; the tree's own refusals (depth, cycle): 422;
 * - a change by another request meanwhile, or a lock conflict (REQ-RUNTIME-003): 409 with `X-Conflict-Code`
 *   (`CONFLICT_001` and `Retry-After`: nothing was written; {@see WikiConflictAnswer}).
 *
 * Without the feature every action answers 404. Answers are `Cache-Control: no-store, private`. Stateless.
 */
final class WikiTreeBulkController extends AbstractController
{
    /** Largest accepted body (a full batch of ids and the rest). */
    public const MAX_BODY = 65536;

    /** A page id as the browser may send it (the service compares it with the stored id byte for byte). */
    private const ID = '/^[A-Za-z0-9-]{1,36}$/';

    /** Prefix of the rate limiter key (per user). */
    private const LIMITER_KEY = 'nowo_wiki_tree_bulk:';

    /** Headers of every answer: never cached. */
    private const NO_STORE = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];

    /**
     * @param WikiTreeBulk|null $bulk the bulk actions (null: `tree.multi_select` off, 404)
     * @param int $maxBatch `tree.max_batch`
     * @param RateLimiterFactory|null $rateLimiter per-user limiter (`tree.bulk_rate_limiter`, required with the feature)
     */
    public function __construct(
        private readonly WikiSpaceGuard $spaceGuard,
        private readonly ?WikiTreeBulk $bulk = null,
        private readonly int $maxBatch = WikiTreeBulk::MAX_BATCH,
        private readonly ?WikiTokenGuard $tokenGuard = null,
        private readonly ?TranslatorInterface $translator = null,
        private readonly ?WikiConflictAnswer $conflicts = null,
        private readonly ?RateLimiterFactory $rateLimiter = null,
    ) {
    }

    /**
     * @throws NotFoundHttpException without the feature or the action
     * @throws AccessDeniedHttpException without a trusted user, the same origin or a valid token
     * @throws BadRequestHttpException for a body that is not a list of page ids
     */
    #[Route(path: '/tools/wiki/spaces/{spaceSlug}/tree/bulk/{action}', name: 'nowo_wiki_space_tree_bulk', requirements: ['spaceSlug' => WikiRouteLoader::SPACE_SLUG, 'action' => 'move|archive|delete|export|parents'], options: [WikiRouteLoader::ROUTE_KEY_OPTION => 'space_tree_bulk'], methods: ['POST'])]
    public function bulk(Request $request, string $spaceSlug, string $action): Response
    {
        $bulk = $this->bulk ?? throw new NotFoundHttpException('Not found.');
        $user = $this->tokenGuard instanceof WikiTokenGuard && !$this->tokenGuard->isTokenTrusted() ? null : $this->getUser();
        if (!$user instanceof UserInterface) {
            throw new AccessDeniedHttpException('Authentication required.');
        }
        $origin = $request->headers->get('Origin');
        if ($origin !== null ? $origin !== $request->getSchemeAndHttpHost() : $request->headers->get('Sec-Fetch-Site', 'same-origin') !== 'same-origin') {
            throw new AccessDeniedHttpException('Cross-origin request refused.');
        }
        // Audit ZLF-L-1: each action locks and writes up to tree.max_batch pages; limited per user before any work.
        $limit = $this->rateLimiter?->create(self::LIMITER_KEY . $user->getUserIdentifier())->consume();
        if ($limit instanceof RateLimit && !$limit->isAccepted()) {
            return new JsonResponse(['error' => 'rate_limited', 'message' => $this->trans('wiki.tree_bulk.error.rate_limited')], Response::HTTP_TOO_MANY_REQUESTS, self::NO_STORE + ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
        }
        $space = $this->spaceGuard->requireSpace($user, $spaceSlug);
        $body  = $this->body($request);
        if (!$this->isCsrfTokenValid(WikiTreeController::csrfTokenId($space), is_string($body['_token'] ?? null) ? $body['_token'] : '')) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        $ids = $this->ids($body['pages'] ?? null);
        if (count($ids) > $this->maxBatch) {
            return $this->answer(Response::HTTP_UNPROCESSABLE_ENTITY, 'too_many', $this->trans('wiki.tree_bulk.error.too_many', ['%max%' => $this->maxBatch]));
        }
        $kind = $action === 'parents' ? WikiTreeBulkAction::Move : WikiTreeBulkAction::from($action);
        if (!$bulk->supports($kind)) {
            throw new NotFoundHttpException('Not found.');
        }

        try {
            $pages = $bulk->select($user, $space, $ids);
            if ($action === 'parents') {
                $bulk->checkMovable($user, $space, $pages);

                return new JsonResponse($bulk->parents($user, $space, $pages), Response::HTTP_OK, self::NO_STORE);
            }
            $parent = $kind === WikiTreeBulkAction::Move ? $bulk->parent($user, $space, $this->parentId($body)) : null;
            $bulk->check($user, $space, $kind, $pages, $parent);

            return match ($kind) {
                WikiTreeBulkAction::Export => $this->export($bulk, $user, $space, $pages, $body['format'] ?? null),
                WikiTreeBulkAction::Delete => ($body['preview'] ?? false) === true
                    ? $this->done($kind, WikiTreeBulk::topmost($kind, $pages), $bulk->deleteCount($user, $space, WikiTreeBulk::topmost($kind, $pages)), 'wiki.tree_bulk.delete_confirm')
                    : $this->write($request, $bulk, $user, $space, $kind, $pages, null),
                default => $this->write($request, $bulk, $user, $space, $kind, $pages, $parent),
            };
        } catch (WikiTreeBulkRefusedException $refusal) {
            return $this->refusal($kind, $refusal);
        }
    }

    /**
     * @param list<WikiPage> $pages
     *
     * @throws WikiTreeBulkRefusedException
     */
    private function write(Request $request, WikiTreeBulk $bulk, UserInterface $user, WikiSpace $space, WikiTreeBulkAction $action, array $pages, ?WikiPage $parent): Response
    {
        $count = $action === WikiTreeBulkAction::Delete ? $bulk->deleteCount($user, $space, WikiTreeBulk::topmost($action, $pages)) : null;
        try {
            $taken = $bulk->run($user, $space, $action, $pages, $parent);
        } catch (TransientStorageFailure|RetryableException $failure) {
            // REQ-RUNTIME-003: a lock conflict; one transaction, so nothing was committed (CONFLICT_001).
            return ($this->conflicts ?? new WikiConflictAnswer())->answer($request, $failure) ?? throw $failure;
        }
        $message = $this->trans('wiki.tree_bulk.done.' . $action->value, ['%count%' => $count ?? count($taken), '%parent%' => $parent?->getTitle() ?? $this->trans('wiki.tree.move_root')]);
        $this->addFlash('success', $message);

        return $this->done($action, $taken, $count ?? count($taken), null, $message);
    }

    /**
     * @param list<WikiPage> $pages
     */
    private function export(WikiTreeBulk $bulk, UserInterface $user, WikiSpace $space, array $pages, mixed $format): BinaryFileResponse
    {
        $format = $format === WikiInterchangeFormat::Notion->value ? WikiInterchangeFormat::Notion : WikiInterchangeFormat::Outline;
        $result = $bulk->export($user, $space, $pages, $format);
        // Explicit Content-Type: BinaryFileResponse::prepare() would otherwise guess it via symfony/mime (not required).
        $response = new BinaryFileResponse($result['path'], Response::HTTP_OK, ['Content-Type' => 'application/zip'] + self::NO_STORE);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $space->getSlug() . '-selection-' . $format->value . '-export.zip');
        $response->headers->set('X-Wiki-Exported-Pages', (string) $result['pages']);
        $response->deleteFileAfterSend(true);

        return $response;
    }

    /**
     * @param list<WikiPage> $pages
     */
    private function done(WikiTreeBulkAction $action, array $pages, int $count, ?string $key, ?string $message = null): JsonResponse
    {
        return new JsonResponse([
            'action'  => $action->value,
            'count'   => $count,
            'pages'   => array_map(static fn (WikiPage $page): string => $page->getId(), $pages),
            'message' => $message ?? $this->trans((string) $key, ['%count%' => $count]),
        ], Response::HTTP_OK, self::NO_STORE);
    }

    private function refusal(WikiTreeBulkAction $action, WikiTreeBulkRefusedException $refusal): JsonResponse
    {
        $page = $refusal->page;

        return match ($refusal->reason) {
            // Never named: the page may be one the person may not see.
            'not_found' => $this->answer(Response::HTTP_NOT_FOUND, 'not_found', $this->trans('wiki.tree_bulk.error.not_found')),
            'forbidden' => $this->answer(Response::HTTP_FORBIDDEN, 'forbidden', $page instanceof WikiPage
                ? $this->trans('wiki.tree_bulk.error.forbidden.' . $action->value, ['%title%' => $page->getTitle()])
                : $this->trans('wiki.tree_bulk.error.forbidden_space'), $page),
            'forbidden_parent' => $this->answer(Response::HTTP_FORBIDDEN, 'forbidden', $page instanceof WikiPage
                ? $this->trans('wiki.tree_bulk.error.forbidden_parent', ['%title%' => $page->getTitle()])
                : $this->trans('wiki.tree_bulk.error.forbidden_root'), $page),
            // Audit ZLF-I-1: the selected page is named, never the sub-page that blocks it (it may be hidden).
            'forbidden_subtree' => $this->answer(Response::HTTP_FORBIDDEN, 'forbidden_subtree', $this->trans('wiki.tree_bulk.error.forbidden_subtree', ['%title%' => $page?->getTitle() ?? '']), $page),
            'invalid_parent'    => $this->answer(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_parent', $this->trans('wiki.tree_bulk.error.invalid_parent', ['%title%' => $page?->getTitle() ?? ''])),
            'too_deep', 'cycle' => $this->answer(Response::HTTP_UNPROCESSABLE_ENTITY, $refusal->reason, $this->trans('wiki.tree.error.' . $refusal->reason)),
            default             => $this->conflict(),
        };
    }

    /** 409: another request changed a selected page meanwhile; the one transaction was rolled back (CONFLICT_001). */
    private function conflict(): JsonResponse
    {
        $headers = (new ConflictResponsePolicy())->headersFor(ConflictCode::RetrySafe);

        return new JsonResponse(['error' => 'conflict', 'code' => ConflictCode::RetrySafe->value, 'message' => $this->trans('wiki.tree_bulk.error.conflict')], Response::HTTP_CONFLICT, $headers + self::NO_STORE);
    }

    private function answer(int $status, string $error, string $message, ?WikiPage $page = null): JsonResponse
    {
        $data = ['error' => $error, 'message' => $message];
        if ($page instanceof WikiPage) {
            $data += ['page' => $page->getId(), 'title' => $page->getTitle()];
        }

        return new JsonResponse($data, $status, self::NO_STORE);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function parentId(array $body): ?string
    {
        $parent = $body['parent'] ?? null;
        if ($parent !== null && (!is_string($parent) || preg_match(self::ID, $parent) !== 1)) {
            throw new BadRequestHttpException('Invalid body.');
        }

        return $parent;
    }

    /**
     * @return list<string>
     */
    private function ids(mixed $pages): array
    {
        if (!is_array($pages) || $pages === [] || !array_is_list($pages)) {
            throw new BadRequestHttpException('Invalid body.');
        }
        $ids = [];
        foreach ($pages as $id) {
            if (!is_string($id) || preg_match(self::ID, $id) !== 1) {
                throw new BadRequestHttpException('Invalid body.');
            }
            $ids[$id] = true;
        }

        /* @var list<string> */
        return array_map(strval(...), array_keys($ids));
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        if (!str_starts_with((string) $request->headers->get('Content-Type'), 'application/json')) {
            throw new UnsupportedMediaTypeHttpException('JSON expected.');
        }
        // Audit ZLF-I-6: at most MAX_BODY + 1 bytes are read from the stream, whatever the client sends.
        $stream  = $request->getContent(true);
        $content = (string) stream_get_contents($stream, self::MAX_BODY + 1);
        if (strlen($content) > self::MAX_BODY) {
            throw new BadRequestHttpException('Body too large.');
        }
        try {
            $body = json_decode($content, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BadRequestHttpException('Invalid JSON.');
        }
        if (!is_array($body) || array_is_list($body)) {
            throw new BadRequestHttpException('Invalid body.');
        }

        /* @var array<string, mixed> $body */
        return $body;
    }

    /**
     * @param array<string, int|string> $params
     */
    private function trans(string $key, array $params = []): string
    {
        return $this->translator?->trans($key, $params, WikiPages::DOMAIN) ?? $key;
    }
}
