<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi;

use Nowo\WikiBundle\Api\Security\WikiApiGuard;
use Nowo\WikiBundle\ClientApi\Controller\WikiClientApiController;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\Security\WikiClientApiListener;
use Nowo\WikiBundle\Routing\WikiRouteLoader;

/**
 * 2.10.0 (client API v1): the client API's routes, added by {@see WikiRouteLoader} under `client_api.prefix` only with
 * `client_api.principal_resolver`. Never copied under tenant paths.
 */
final class WikiClientApiRoutes
{
    /** Route name prefix. */
    public const NAME_PREFIX = 'nowo_wiki_client_v1_';

    private const READ = [WikiClientPrincipal::SCOPE_READ];

    private const COMMENT = [WikiClientPrincipal::SCOPE_READ, WikiClientPrincipal::SCOPE_COMMENT];

    /**
     * name => [path after the prefix, controller method, HTTP method, scopes].
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: list<string>}> (no scope: `POST logout`)
     */
    public const ROUTES = [
        'me'             => ['/me', 'me', 'GET', self::READ],
        'logout'         => ['/logout', 'logout', 'POST', WikiClientApiListener::NO_SCOPE],
        'wikis'          => ['/wikis', 'wikis', 'GET', self::READ],
        'wiki'           => ['/wikis/{wiki}', 'wiki', 'GET', self::READ],
        'pages'          => ['/wikis/{wiki}/pages', 'pages', 'GET', self::READ],
        'page'           => ['/wikis/{wiki}/pages/{page}', 'page', 'GET', self::READ],
        'threads'        => ['/wikis/{wiki}/pages/{page}/threads', 'threads', 'GET', self::READ],
        'thread'         => ['/wikis/{wiki}/pages/{page}/threads/{thread}', 'thread', 'GET', self::READ],
        'search'         => ['/search', 'search', 'GET', self::READ],
        'file'           => ['/wikis/{wiki}/files/{file}', 'file', 'GET', self::READ],
        'thread_create'  => ['/wikis/{wiki}/pages/{page}/threads', 'createThread', 'POST', self::COMMENT],
        'thread_reply'   => ['/wikis/{wiki}/pages/{page}/threads/{thread}/comments', 'reply', 'POST', self::COMMENT],
        'comment_edit'   => ['/wikis/{wiki}/pages/{page}/comments/{comment}', 'editComment', 'PATCH', self::COMMENT],
        'comment_delete' => ['/wikis/{wiki}/pages/{page}/comments/{comment}', 'deleteComment', 'DELETE', self::COMMENT],
    ];

    /** The controller service of every route. */
    public const CONTROLLER = WikiClientApiController::class;

    /**
     * Placeholder requirements: anything else never reaches a controller (404 in the client API's shape).
     *
     * @var array<string, string>
     */
    public const REQUIREMENTS = [
        'wiki' => WikiApiGuard::SLUG_ROUTE,
        'page' => WikiApiGuard::UUID,
        'file' => WikiApiGuard::UUID,
        // Thread and comment ids are uuids (the REST API keeps its wider pattern).
        'thread'  => WikiApiGuard::UUID,
        'comment' => WikiApiGuard::UUID,
    ];
}
