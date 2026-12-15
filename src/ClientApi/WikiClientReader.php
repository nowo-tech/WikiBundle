<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use DateTimeImmutable;
use LogicException;
use Nowo\WikiBundle\Api\Hook\WikiApiCommentLevelPolicyInterface;
use Nowo\WikiBundle\Api\Hook\WikiApiUsersInterface;
use Nowo\WikiBundle\Api\Operation\WikiApiComments;
use Nowo\WikiBundle\Api\Operation\WikiApiDelegatedOperations;
use Nowo\WikiBundle\Api\Operation\WikiApiPageReadOperations;
use Nowo\WikiBundle\Api\Operation\WikiApiSearchOperations;
use Nowo\WikiBundle\Api\Operation\WikiApiWikiOperations;
use Nowo\WikiBundle\Api\Security\WikiApiGuard;
use Nowo\WikiBundle\Api\Serializer\WikiApiContent;
use Nowo\WikiBundle\Api\Value\WikiApiWiki;
use Nowo\WikiBundle\Api\Value\WikiApiWikiFilter;
use Nowo\WikiBundle\Api\WikiApiRefusal;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientContextPolicyInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientContext;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientWebUrlTarget;
use Nowo\WikiBundle\Entity\WikiComment;
use Nowo\WikiBundle\Entity\WikiCommentThread;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\History\WikiAuthorLabel;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Repository\WikiCommentRepositoryInterface;
use Nowo\WikiBundle\User\WikiUsers;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_filter;
use function array_map;
use function array_values;
use function is_array;
use function is_string;

/**
 * 2.10.0 (client API v1, Beacon spec 281 D1): the client API's reads. A thin layer over the wiki API's operations, run
 * with the call's read principal (level `read`, *where* of the context), so reach, plan, the person's rights, the
 * per-viewer render and every refusal are the wiki API's; it adds the client's shape:
 *
 * - `web_url` on wikis, pages, search hits, threads and comments ({@see WikiClientWebUrls}; null without a resolver);
 * - page and comment bodies in the viewer view only, with host files pointing to the client API's download
 *   ({@see WikiClientFileLinks}) and files outside the reach neutralised by the render;
 * - on each comment `author.id` (the host's public id, for display: given only beside a real name or for the caller's own
 *   comment, never beside an opaque label), `can_edit` and `can_delete` (own comment, `wiki:comment`, and the person's
 *   `Comment` right on a writable wiki, as the comment writes decide).
 *
 * Stateless.
 */
final readonly class WikiClientReader
{
    public function __construct(
        private WikiApiWikiOperations $wikis,
        private WikiApiPageReadOperations $pages,
        private WikiApiSearchOperations $search,
        private WikiApiComments $comments,
        private WikiApiDelegatedOperations $files,
        private WikiApiGuard $guard,
        private WikiClientContextPolicyInterface $contexts,
        private WikiClientWebUrls $webUrls,
        private WikiApiUsersInterface $users,
        private WikiAuthorLabel $labels,
        private WikiApiCommentLevelPolicyInterface $commentLevel,
        private string $prefix,
        private ?WikiUsers $directory = null,
        private ?WikiCommentRepositoryInterface $commentRepository = null,
        private bool $serverLogout = false,
        private ?string $baseUrl = null,
    ) {
    }

    /**
     * `GET me`: who the token is, its scopes and contexts, and what this server offers.
     *
     * @return array<string, mixed>
     */
    public function me(WikiClientCall $call): array
    {
        return [
            'api_version' => 1,
            'user'        => ['id' => $this->users->apiId(WikiUserRefs::securityUser($call->client->user))],
            'scopes'      => $call->client->scopes,
            'context'     => $call->contextKey,
            'contexts'    => array_map(static fn (WikiClientContext $context): array => $context->toArray(), $this->contexts->contextsFor($call->client)),
            'features'    => ['comments' => $this->commentsEnabled(), 'comment_writes' => $this->commentsEnabled() && $call->client->hasScope(WikiClientPrincipal::SCOPE_COMMENT), 'server_logout' => $this->serverLogout],
        ];
    }

    /**
     * `GET wikis?page=`.
     *
     * @throws WikiApiRefusal
     *
     * @return array<string, mixed>
     */
    public function wikis(WikiClientCall $call, int $page): array
    {
        $answer          = $this->wikis->list($call->principal, new WikiApiWikiFilter(), $page);
        $answer['wikis'] = array_map(fn (array $wiki): array => $this->withWikiUrl($call, $wiki), $answer['wikis']);

        return $answer;
    }

    /**
     * `GET wikis/{wiki}`.
     *
     * @throws WikiApiRefusal
     *
     * @return array<string, mixed>
     */
    public function wiki(WikiClientCall $call, string $slug): array
    {
        return $this->withWikiUrl($call, $this->wikis->get($call->principal, $slug));
    }

    /**
     * `GET wikis/{wiki}/pages?parent=&updated_since=&page=`: live pages only (a read token never lists archived ones).
     *
     * @throws WikiApiRefusal
     *
     * @return array<string, mixed>
     */
    public function pages(WikiClientCall $call, string $slug, ?string $parent, ?DateTimeImmutable $updatedSince, int $page): array
    {
        $wiki            = $this->guard->wiki($call->principal, $slug);
        $answer          = $this->pages->list($call->principal, $slug, $parent, null, $updatedSince, $page);
        $answer['pages'] = array_map(fn (array $row): array => $row + ['web_url' => $this->pageUrl($call, $wiki, $row)], $answer['pages']);

        return $answer;
    }

    /**
     * `GET wikis/{wiki}/pages/{page}`: the page in the viewer view, its host files pointing to the client API.
     *
     * @throws WikiApiRefusal
     *
     * @return array<string, mixed>
     */
    public function page(WikiClientCall $call, Request $request, string $slug, string $pageId): array
    {
        $wiki = $this->guard->wiki($call->principal, $slug);
        $body = $this->pages->get($call->principal, $slug, $pageId, $this->fileLinks($request));

        return $body + ['web_url' => $this->pageUrl($call, $wiki, $body)];
    }

    /**
     * `GET search?q=&wiki=&page=`.
     *
     * @param list<string> $slugs
     *
     * @throws WikiApiRefusal
     *
     * @return array<string, mixed>
     */
    public function search(WikiClientCall $call, string $query, array $slugs, int $page): array
    {
        $answer = $this->search->search($call->principal, $query, $slugs, $page);
        $hits   = [];
        foreach ($answer['hits'] as $hit) {
            $found  = is_array($hit['page'] ?? null) ? $hit['page'] : [];
            $hits[] = $hit + ['web_url' => $this->webUrls->of(new WikiClientWebUrlTarget(
                WikiClientWebUrlTarget::KIND_PAGE,
                $call->principal->userRef(),
                $call->contextKey,
                $this->text($found['wiki'] ?? null),
                null,
                $this->text($found['id'] ?? null),
                $this->text($found['slug'] ?? null),
            ))];
        }
        $answer['hits'] = $hits;

        return $answer;
    }

    /**
     * `GET wikis/{wiki}/pages/{page}/threads`.
     *
     * @throws WikiApiRefusal
     *
     * @return array{threads: list<array<string, mixed>>, truncated: bool}
     */
    public function threads(WikiClientCall $call, Request $request, string $slug, string $pageId): array
    {
        [$wiki, $page] = $this->commentPage($call, $slug, $pageId);
        $user          = WikiUserRefs::securityUser($call->principal->userRef());
        $all           = $this->comments->call(fn (): array => $this->comments->service()->threadEntities($user, $page->getSpace(), $page));
        $mayChange     = $this->mayChangeOwn($call, $wiki, $page);
        $links         = $this->fileLinks($request);
        $threads       = [];
        foreach ($all['threads'] as $thread) {
            // Spec 281: page-level threads only; inline (anchored) ones stay in the web editor.
            if (!$thread->isPageLevel()) {
                continue;
            }
            $threads[] = $this->thread($call, $wiki, $page, $thread, $all['comments'][$thread->getId()] ?? [], $mayChange, $links);
        }

        return ['threads' => $threads, 'truncated' => $all['truncated']];
    }

    /**
     * `GET wikis/{wiki}/pages/{page}/threads/{thread}` (also the answer of the comment writes).
     *
     * @throws WikiApiRefusal
     *
     * @return array<string, mixed>
     */
    public function oneThread(WikiClientCall $call, Request $request, string $slug, string $pageId, string $threadId): array
    {
        [$wiki, $page] = $this->commentPage($call, $slug, $pageId);
        $user          = WikiUserRefs::securityUser($call->principal->userRef());
        $one           = $this->comments->call(fn (): array => $this->comments->service()->threadEntity($user, $page->getSpace(), $page, $threadId));
        if (!$one['thread']->isPageLevel()) {
            throw WikiApiRefusal::notFound();
        }

        return $this->thread($call, $wiki, $page, $one['thread'], $one['comments'], $this->mayChangeOwn($call, $wiki, $page), $this->fileLinks($request));
    }

    /**
     * `GET wikis/{wiki}/files/{file}`: the host's download, for a file the principal can reach (the wiki in the context,
     * the person's access to it, then the host's check of the file), as an attachment the browser may not run.
     *
     * @throws WikiApiRefusal
     */
    public function file(WikiClientCall $call, string $slug, string $fileUuid): Response
    {
        $response = $this->files->download($call->principal, $slug, $fileUuid);
        // Spec 281: the bytes as a 2xx, never a redirect (a storage URL must not reach the client). A files hook that
        // answers anything else is a host error: fail closed (500, logged by class).
        if (!$response->isSuccessful()) {
            throw new LogicException('The wiki files hook must stream the file (2xx), never redirect.');
        }

        return $response;
    }

    /**
     * The page a comment read or write is about, found with the read principal: the wiki in reach, the live page with
     * every ancestor, `ViewComments` on it.
     *
     * @throws WikiApiRefusal
     *
     * @return array{0: WikiApiWiki, 1: WikiPage}
     */
    public function commentPage(WikiClientCall $call, string $slug, string $pageId, ?string $threadId = null, ?string $commentId = null): array
    {
        $this->comments->service();
        $wiki = $this->guard->wiki($call->principal, $slug);
        $page = $this->guard->page($call->principal, $wiki, $pageId);
        $this->guard->require($call->principal, WikiAction::ViewComments, $page->getSpace(), $page);
        if ($threadId !== null) {
            $user = WikiUserRefs::securityUser($call->principal->userRef());
            $this->pageLevel($this->comments->call(fn (): array => $this->comments->service()->threadEntity($user, $page->getSpace(), $page, $threadId))['thread']);
        }
        if ($commentId !== null) {
            $comment = $this->commentRepository?->comment($page, $commentId);
            // An unknown comment is left to the write, which answers its own 404.
            if ($comment instanceof WikiComment) {
                $this->pageLevel($comment->getThread());
            }
        }

        return [$wiki, $page];
    }

    /**
     * Spec 281: the client API never reads nor writes an inline (anchored) thread: it does not exist here (404).
     *
     * @throws WikiApiRefusal
     */
    private function pageLevel(WikiCommentThread $thread): void
    {
        if (!$thread->isPageLevel()) {
            throw WikiApiRefusal::notFound();
        }
    }

    /**
     * One thread in the client's shape.
     *
     * @param list<WikiComment> $comments
     *
     * @return array<string, mixed>
     */
    private function thread(WikiClientCall $call, WikiApiWiki $wiki, WikiPage $page, WikiCommentThread $thread, array $comments, bool $mayChange, WikiClientFileLinks $links): array
    {
        $body   = $this->comments->thread($call->principal, $page, $thread, $comments, WikiApiContent::VIEWER, $links);
        $named  = $this->named($comments, $page);
        $items  = is_array($body['comments'] ?? null) ? $body['comments'] : [];
        $shaped = [];
        foreach ($comments as $index => $comment) {
            $item   = is_array($items[$index] ?? null) ? $items[$index] : [];
            $author = $comment->isDeleted() ? null : $comment->getAuthor();
            $own    = $author !== null && $this->guard->isUser($call->principal, $author);
            if (is_array($item['author'] ?? null) && $author !== null) {
                $item['author']['id'] = $own || ($named[$index] ?? false) ? $this->users->apiId($this->directory?->resolve($author) ?? $author) : null;
            }
            $item['can_edit']   = $own && $mayChange;
            $item['can_delete'] = $own && $mayChange;
            $item['web_url']    = $this->webUrls->of($this->target(WikiClientWebUrlTarget::KIND_COMMENT, $call, $wiki, $page, $thread->getId(), (string) $comment->getId()));
            $shaped[]           = $item;
        }
        $body['comments'] = $shaped;

        return $body + ['web_url' => $this->webUrls->of($this->target(WikiClientWebUrlTarget::KIND_THREAD, $call, $wiki, $page, $thread->getId()))];
    }

    /**
     * Whether the caller may change their own comments on the page: `wiki:comment`, a writable wiki, and the `Comment`
     * right exactly as the comment writes check it.
     */
    private function mayChangeOwn(WikiClientCall $call, WikiApiWiki $wiki, WikiPage $page): bool
    {
        if (!$call->client->hasScope(WikiClientPrincipal::SCOPE_COMMENT)) {
            return false;
        }
        try {
            $this->guard->requireWritable($wiki);
            // The write's own steps: the comment level policy (the client call's read principal), then the person.
            if (!$this->commentLevel->allowsComment($call->principal, $wiki)) {
                return false;
            }
            $this->guard->requirePersonAfterLevel($call->principal, WikiAction::Comment, $page->getSpace(), $page);
        } catch (WikiApiRefusal) {
            return false;
        }

        return true;
    }

    /**
     * Whether each comment's author is shown under a real name (the history policy): only then is their id given.
     *
     * @param list<WikiComment> $comments
     *
     * @return array<int, bool>
     */
    private function named(array $comments, WikiPage $page): array
    {
        $authors = array_filter(array_map(static fn (WikiComment $comment): ?object => $comment->isDeleted() ? null : $comment->getAuthor(), $comments), static fn (?object $author): bool => $author !== null);
        if ($authors === []) {
            return [];
        }
        $presented = $this->labels->presentAll(array_values($authors), $page);
        $named     = [];
        $position  = 0;
        foreach ($authors as $index => $author) {
            $named[$index] = $presented[$position++]['named'];
        }

        return $named;
    }

    private function commentsEnabled(): bool
    {
        try {
            $this->comments->service();
        } catch (WikiApiRefusal) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $wiki
     *
     * @return array<string, mixed>
     */
    private function withWikiUrl(WikiClientCall $call, array $wiki): array
    {
        return $wiki + ['web_url' => $this->webUrls->of(new WikiClientWebUrlTarget(
            WikiClientWebUrlTarget::KIND_WIKI,
            $call->principal->userRef(),
            $call->contextKey,
            $this->text($wiki['slug'] ?? null),
            is_string($wiki['id'] ?? null) ? $wiki['id'] : null,
        ))];
    }

    /**
     * @param array<string, mixed> $page
     */
    private function pageUrl(WikiClientCall $call, WikiApiWiki $wiki, array $page): ?string
    {
        return $this->webUrls->of(new WikiClientWebUrlTarget(
            WikiClientWebUrlTarget::KIND_PAGE,
            $call->principal->userRef(),
            $call->contextKey,
            $wiki->slug,
            $wiki->spaceId,
            $this->text($page['id'] ?? null),
            is_string($page['slug'] ?? null) ? $page['slug'] : null,
        ));
    }

    private function target(string $kind, WikiClientCall $call, WikiApiWiki $wiki, WikiPage $page, string $threadId, ?string $commentId = null): WikiClientWebUrlTarget
    {
        return new WikiClientWebUrlTarget($kind, $call->principal->userRef(), $call->contextKey, $wiki->slug, $wiki->spaceId, $page->getId(), $page->getSlug(), $threadId, $commentId);
    }

    /** The absolute file links of a render of this wiki's pages and comments. */
    private function fileLinks(Request $request): WikiClientFileLinks
    {
        // `client_api.base_url`, else the request's scheme, host and base path (behind a proxy: trusted_proxies and
        // trusted_hosts, so the scheme is https and the host one of the app's).
        return new WikiClientFileLinks($this->baseUrl !== null ? $this->baseUrl . $this->prefix : $request->getUriForPath($this->prefix));
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
