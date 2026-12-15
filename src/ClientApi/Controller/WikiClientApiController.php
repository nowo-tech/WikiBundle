<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi\Controller;

use Nowo\WikiBundle\Api\Operation\WikiApiCommentWriteOperations;
use Nowo\WikiBundle\Api\Security\WikiApiIdempotencyListener;
use Nowo\WikiBundle\Api\WikiApiInput;
use Nowo\WikiBundle\Api\WikiApiQuery;
use Nowo\WikiBundle\Api\WikiApiRefusal;
use Nowo\WikiBundle\ClientApi\WikiClientApiException;
use Nowo\WikiBundle\ClientApi\WikiClientCall;
use Nowo\WikiBundle\ClientApi\WikiClientCommentLevelPolicy;
use Nowo\WikiBundle\ClientApi\WikiClientLogout;
use Nowo\WikiBundle\ClientApi\WikiClientReader;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function is_scalar;

/**
 * 2.10.0 (client API v1, Beacon spec 281 D1): the client API's routes. Thin: parse, call the reader or one comment
 * operation, answer.
 *
 * Comment writes run the wiki API's comment operations with the call's read principal: their level step is the comment
 * level policy ({@see WikiClientCommentLevelPolicy}), the person's `Comment` and the rest run as for any token. A thread
 * is answered as the read principal sees it, the same as `GET …/threads/{thread}`, never with the page source.
 * `Idempotency-Key` is optional on every write (the wiki API's store, scoped to the token).
 */
final readonly class WikiClientApiController
{
    public function __construct(
        private WikiClientReader $reader,
        private WikiApiCommentWriteOperations $writes,
        private int $maxBodyBytes,
        private ?WikiClientLogout $logout = null,
    ) {
    }

    /** `POST logout`: always `204` (no scope, account, module or context check). */
    public function logout(Request $request): Response
    {
        return ($this->logout ?? new WikiClientLogout())->signOut($request);
    }

    public function me(Request $request): JsonResponse
    {
        return new JsonResponse($this->reader->me(WikiClientCall::of($request)));
    }

    public function wikis(Request $request): JsonResponse
    {
        return new JsonResponse($this->reader->wikis(WikiClientCall::of($request), (new WikiApiQuery($request))->page()));
    }

    public function wiki(Request $request, string $wiki): JsonResponse
    {
        return new JsonResponse($this->reader->wiki(WikiClientCall::of($request), $wiki));
    }

    public function pages(Request $request, string $wiki): JsonResponse
    {
        $query = new WikiApiQuery($request);

        return new JsonResponse($this->reader->pages(WikiClientCall::of($request), $wiki, $query->string('parent', 36), $query->date('updated_since'), $query->page()));
    }

    public function page(Request $request, string $wiki, string $page): JsonResponse
    {
        return new JsonResponse($this->reader->page(WikiClientCall::of($request), $request, $wiki, $page));
    }

    public function threads(Request $request, string $wiki, string $page): JsonResponse
    {
        return new JsonResponse($this->reader->threads(WikiClientCall::of($request), $request, $wiki, $page));
    }

    public function thread(Request $request, string $wiki, string $page, string $thread): JsonResponse
    {
        return new JsonResponse($this->reader->oneThread(WikiClientCall::of($request), $request, $wiki, $page, $thread));
    }

    public function search(Request $request): JsonResponse
    {
        $query = new WikiApiQuery($request);

        return new JsonResponse($this->reader->search(WikiClientCall::of($request), $query->string('q', 800) ?? '', $query->strings('wiki'), $query->page()));
    }

    public function file(Request $request, string $wiki, string $file): Response
    {
        return $this->reader->file(WikiClientCall::of($request), $wiki, $file);
    }

    /** `POST …/threads` `{body}`: a page-level thread. */
    public function createThread(Request $request, string $wiki, string $page): JsonResponse
    {
        $call  = WikiClientCall::of($request);
        $input = $this->input($request, $call, $wiki, $page);
        foreach (['anchor', 'quote'] as $field) {
            // Spec 281: inline (anchored) comments stay in the web editor; a page-level thread only.
            if ($input->hasValue($field)) {
                throw new WikiClientApiException('anchor_not_supported', Response::HTTP_FORBIDDEN, ['field' => $field]);
            }
        }
        [$body, $target, $written] = $this->writes->create($call->principal, $wiki, $page, $input);
        WikiApiIdempotencyListener::target($request, $target->slug, $written->getId());

        return $this->written($request, $call, $input, $wiki, $page, $body, Response::HTTP_CREATED);
    }

    /** `POST …/threads/{thread}/comments` `{body}`. */
    public function reply(Request $request, string $wiki, string $page, string $thread): JsonResponse
    {
        $call                      = WikiClientCall::of($request);
        $input                     = $this->input($request, $call, $wiki, $page, $thread);
        [$body, $target, $written] = $this->writes->reply($call->principal, $wiki, $page, $thread, $input);
        WikiApiIdempotencyListener::target($request, $target->slug, $written->getId());

        return $this->written($request, $call, $input, $wiki, $page, $body, Response::HTTP_CREATED);
    }

    /** `PATCH …/comments/{comment}` `{body}`: one's own comment only. */
    public function editComment(Request $request, string $wiki, string $page, string $comment): JsonResponse
    {
        $call                      = WikiClientCall::of($request);
        $input                     = $this->input($request, $call, $wiki, $page, null, $comment);
        [$body, $target, $written] = $this->writes->edit($call->principal, $wiki, $page, $comment, $input, true);
        WikiApiIdempotencyListener::target($request, $target->slug, $written->getId());

        return $this->written($request, $call, $input, $wiki, $page, $body);
    }

    /** `DELETE …/comments/{comment}`: one's own comment only (a client token never moderates). */
    public function deleteComment(Request $request, string $wiki, string $page, string $comment): Response
    {
        $call = WikiClientCall::of($request);
        $this->reader->commentPage($call, $wiki, $page, null, $comment);
        [$target, $written] = $this->writes->delete($call->principal, $wiki, $page, $comment, true);
        WikiApiIdempotencyListener::target($request, $target->slug, $written->getId());

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * The body of a comment write, once the page was found with the read principal (so the comment principal never
     * reaches a page the read principal does not).
     *
     * @throws WikiApiRefusal
     */
    private function input(Request $request, WikiClientCall $call, string $wiki, string $page, ?string $thread = null, ?string $comment = null): WikiApiInput
    {
        $this->reader->commentPage($call, $wiki, $page, $thread, $comment);

        return WikiApiInput::fromRequest($request, $this->maxBodyBytes);
    }

    /**
     * The written thread as the read principal sees it.
     *
     * @param array<string, mixed> $written the operation's answer (its `id` names the thread)
     *
     * @throws WikiApiRefusal
     */
    private function written(Request $request, WikiClientCall $call, WikiApiInput $input, string $wiki, string $page, array $written, int $status = Response::HTTP_OK): JsonResponse
    {
        $id       = $written['id'] ?? null;
        $body     = $this->reader->oneThread($call, $request, $wiki, $page, is_scalar($id) ? (string) $id : '');
        $warnings = $input->warnings();

        return new JsonResponse($warnings === [] ? $body : $body + ['warnings' => $warnings], $status);
    }
}
