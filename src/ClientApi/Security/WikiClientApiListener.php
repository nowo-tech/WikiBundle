<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi\Security;

use Doctrine\DBAL\Exception\RetryableException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\TransactionDoctrine\ConflictCode;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Nowo\WikiBundle\Api\Hook\WikiApiRateLimiterInterface;
use Nowo\WikiBundle\Api\Security\WikiApiIdempotencyListener;
use Nowo\WikiBundle\Api\Security\WikiApiRequestListener;
use Nowo\WikiBundle\Api\Value\WikiApiRateLimitState;
use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Api\WikiApiPrincipal;
use Nowo\WikiBundle\Api\WikiApiRefusal;
use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientContextPolicyInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\WikiClientApiException;
use Nowo\WikiBundle\ClientApi\WikiClientCall;
use Nowo\WikiBundle\Correlation\WikiRequestCorrelation;
use Nowo\WikiBundle\Event\WikiClientApiDeniedEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\UnexpectedSessionUsageException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_key_exists;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function max;
use function preg_match;
use function rawurldecode;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function time;

/**
 * 2.10.0 (client API v1, Beacon spec 281 D1): what every client API request goes through before its controller, after the
 * firewall ran {@see WikiClientAuthenticator}, and the way every answer leaves. In this order, the first failure answers:
 *
 * 1. the principal the authenticator resolved, behind the same security user on a secured firewall (else the host forgot
 *    the firewall: `500 server_error`, logged; the API fails closed);
 * 2. the person's budget (`api.hooks.rate_limiter` `consume()`, the token's bucket) — `429 rate_limited` + `Retry-After`;
 *    spent before every refusal that follows, so a client looping on a refusal is bounded per token;
 * 3. the account (`WikiAccessCheckerInterface::canAccess()`) — `401 invalid_token`; then the host's explicit signal of a
 *    lost wiki module — `403 module_forbidden` (`module: wiki`, no `WWW-Authenticate`);
 * 4. the route's scopes ({@see self::ROUTE_SCOPE}: `wiki:read`, and `wiki:comment` too on comment writes) —
 *    `403 insufficient_scope`;
 * 5. the context: the token's bound context, else the context header (`400 invalid_context` / `context_required`),
 *    checked by the host's {@see WikiClientContextPolicyInterface} on every request — `403 context_forbidden` (one
 *    answer); a `whereFor()` of `everything()` is a host error — `500 server_error`, logged.
 *
 * Then the call holds a wiki API principal at level `read` (`where` from the context, channel `app`), so the wiki API's
 * guard and operations decide everything else: the token never widens what the person can see. Every refusal dispatches
 * {@see WikiClientApiDeniedEvent} (ids and codes). Answers are `Cache-Control: no-store, private`, `nosniff`, never set
 * a cookie, and every error carries `request_id` (the host's correlation id, else null). Stateless: nothing of a request
 * is kept on the service.
 */
final readonly class WikiClientApiListener implements EventSubscriberInterface
{
    /** Route default marking the client API's routes, with the scopes the route needs (a list). */
    public const ROUTE_SCOPE = '_nowo_wiki_client_scope';

    /**
     * The scopes of `POST logout`: none. No scope, account, module or context check (a token may always be given up,
     * also after its person lost the wiki); a budget of its own ({@see self::LOGOUT_KEY_PREFIX}).
     */
    public const NO_SCOPE = [];

    /** `POST logout` spends the rate limiter under `logout:<tokenId>`, apart from the token's other requests. */
    public const LOGOUT_KEY_PREFIX = 'logout:';

    /** The body fields of `403 module_forbidden`. */
    private const MODULE_FORBIDDEN_BODY = ['message' => 'The wiki is not available for this account.', 'module' => 'wiki'];

    private const RATE_LIMIT = '_nowo_wiki_client_rate_limit';

    public function __construct(
        private WikiClientContextPolicyInterface $contexts,
        private WikiAccessCheckerInterface $accessChecker,
        private TokenStorageInterface $tokenStorage,
        private WikiTokenGuard $tokenGuard,
        private WikiApiRateLimiterInterface $rateLimiter,
        private string $prefix,
        private string $contextHeader = 'X-Beacon-Context',
        private ?EventDispatcherInterface $events = null,
        private LoggerInterface $logger = new NullLogger(),
        private ?ConflictResponsePolicy $conflictPolicy = null,
        private ?WikiRequestCorrelation $correlation = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // The firewall is at 8.
            KernelEvents::REQUEST  => ['onRequest', 7],
            KernelEvents::RESPONSE => 'onResponse',
            // Before the wiki's storage-failure subscriber (-64) and the kernel's error page.
            KernelEvents::EXCEPTION => ['onException', 16],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $scopes  = $request->attributes->get(self::ROUTE_SCOPE);
        if (!$event->isMainRequest() || !is_array($scopes)) {
            return;
        }
        try {
            if ($scopes === self::NO_SCOPE) {
                // Logout: the principal and a budget of its own, so the token's reads never starve its sign-out.
                $client = $this->client($request);
                $this->spend($request, $client, WikiClientAuthenticator::network($request->getClientIp()), self::LOGOUT_KEY_PREFIX);

                return;
            }
            $request->attributes->set(WikiClientCall::ATTRIBUTE, $this->enter($request, $scopes));
        } catch (WikiClientApiException $refusal) {
            $event->setResponse($this->answer($refusal));
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$this->isClientRequest($request)) {
            return;
        }
        $response = $event->getResponse();
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Stateless: never a cookie (a session a listener opened, a remember-me).
        foreach ($response->headers->getCookies() as $cookie) {
            $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
        }
        $state = $request->attributes->get(self::RATE_LIMIT);
        if ($state instanceof WikiApiRateLimitState) {
            $response->headers->set('X-RateLimit-Limit', (string) $state->limit);
            $response->headers->set('X-RateLimit-Remaining', (string) $state->remaining);
            $response->headers->set('X-RateLimit-Reset', (string) $state->resetAt);
        }
        $this->addRequestId($response);
    }

    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$this->isClientRequest($request)) {
            return;
        }
        $event->setResponse($this->answer($this->refusalFor($event->getThrowable(), $request)));
    }

    /**
     * @param array<mixed> $scopes
     *
     * @throws WikiClientApiException
     */
    private function enter(Request $request, array $scopes): WikiClientCall
    {
        $client  = $this->client($request);
        $network = WikiClientAuthenticator::network($request->getClientIp());
        $this->spend($request, $client, $network);
        if (!$this->accessChecker->canAccess(WikiUserRefs::securityUser($client->user))) {
            // A disabled or anonymised account: the client signs out.
            $this->deny('invalid_token', Response::HTTP_UNAUTHORIZED, $client, $network, ['WWW-Authenticate' => 'Bearer error="invalid_token"'], 'account_inactive');
        }
        if ($request->attributes->get(WikiClientAuthenticator::MODULE_FORBIDDEN) === true) {
            // Only the host's explicit signal means "module lost": 403, the client hides the wiki and keeps its session.
            $this->deny('module_forbidden', Response::HTTP_FORBIDDEN, $client, $network, [], null, self::MODULE_FORBIDDEN_BODY);
        }
        foreach ($scopes as $scope) {
            if (!is_string($scope) || !$client->hasScope($scope)) {
                $this->deny('insufficient_scope', Response::HTTP_FORBIDDEN, $client, $network, ['WWW-Authenticate' => sprintf('Bearer error="insufficient_scope", scope="%s"', implode(' ', $this->strings($scopes)))]);
            }
        }
        $context = $this->context($client, $request->headers->get($this->contextHeader), $network);
        $where   = $this->contexts->whereFor($client, $context);
        if ($where->isEverything()) {
            // A context is a list of owners and wikis; everything() would open every wiki of the person. A host error.
            $this->logger->error('Wiki client API: WikiClientContextPolicyInterface::whereFor() must not return WikiApiWhere::everything().', ['bundle' => 'nowo_wiki']);
            $this->deny('server_error', Response::HTTP_INTERNAL_SERVER_ERROR, $client, $network, [], 'context_everything');
        }

        return new WikiClientCall($client, WikiApiPrincipal::of($client->user, WikiApiLevel::Read, $where, $client->tokenId, $this->tokenName($client), WikiClientCall::CHANNEL), $context);
    }

    /**
     * Step 1: the principal the authenticator resolved, behind the same security user, on a secured firewall.
     *
     * @throws WikiClientApiException 500 when the host forgot the firewall
     */
    private function client(Request $request): WikiClientPrincipal
    {
        $client = $request->attributes->get(WikiClientAuthenticator::ATTRIBUTE);
        try {
            $user = $this->tokenStorage->getToken()?->getUser();
        } catch (UnexpectedSessionUsageException) {
            $user = null;
        }
        if (!$client instanceof WikiClientPrincipal || !$user instanceof UserInterface || !$this->tokenGuard->isTokenTrusted() || !WikiUserRefs::fromUser($user)->isSameUserAs($client->user)) {
            $this->logger->error('Wiki client API: no principal behind the security user. The client API must sit behind a stateless firewall with nowo_wiki.client_api.authenticator.', ['bundle' => 'nowo_wiki']);

            throw new WikiClientApiException('server_error', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $client;
    }

    /**
     * One request of the token's budget, before every refusal that follows the token's validation.
     *
     * @throws WikiClientApiException 429 when spent
     */
    private function spend(Request $request, WikiClientPrincipal $client, ?string $network, string $keyPrefix = ''): void
    {
        $state = $this->rateLimiter->consume(WikiApiPrincipal::of($client->user, WikiApiLevel::Read, WikiApiWhere::limitedTo([], []), $keyPrefix . $client->tokenId, $this->tokenName($client), WikiClientCall::CHANNEL));
        $request->attributes->set(self::RATE_LIMIT, $state);
        if (!$state->accepted) {
            $this->deny('rate_limited', Response::HTTP_TOO_MANY_REQUESTS, $client, $network, ['Retry-After' => (string) max(1, $state->resetAt - time())]);
        }
    }

    /**
     * The context of the request: the token's bound context (a header naming another one is refused), else the header.
     *
     * @throws WikiClientApiException
     */
    private function context(WikiClientPrincipal $client, ?string $header, ?string $network): string
    {
        if ($header !== null && (strlen($header) > WikiClientAuthenticator::MAX_CONTEXT_LENGTH || preg_match(WikiClientPrincipal::KEY_PATTERN, $header) !== 1)) {
            $this->deny('invalid_context', Response::HTTP_BAD_REQUEST, $client, $network);
        }
        $context = $client->contextKey ?? $header;
        if ($context === null) {
            $this->deny('context_required', Response::HTTP_BAD_REQUEST, $client, $network);
        }
        // A token bound to a context never opens another one; the membership is re-checked on every request.
        if (($header !== null && $header !== $context) || !$this->contexts->allows($client, $context)) {
            $this->deny('context_forbidden', Response::HTTP_FORBIDDEN, $client, $network);
        }

        return $context;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $extra body fields (`message` and `module` of `module_forbidden`)
     *
     * @throws WikiClientApiException always
     */
    private function deny(string $error, int $status, WikiClientPrincipal $client, ?string $network, array $headers = [], ?string $reason = null, array $extra = []): never
    {
        $this->events?->dispatch(new WikiClientApiDeniedEvent($reason ?? $error, $client->tokenId, $client->user->id, $network), WikiEvents::CLIENT_API_DENIED);

        throw new WikiClientApiException($error, $status, $extra, $headers);
    }

    private function tokenName(WikiClientPrincipal $client): string
    {
        return $client->tokenName !== '' ? $client->tokenName : WikiClientCall::CHANNEL;
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<string>
     */
    private function strings(array $values): array
    {
        $strings = [];
        foreach ($values as $value) {
            if (is_string($value)) {
                $strings[] = $value;
            }
        }

        return $strings;
    }

    private function isClientRequest(Request $request): bool
    {
        if ($request->attributes->has(self::ROUTE_SCOPE)) {
            return true;
        }

        // No route matched: an unknown path under the prefix answers like the rest of the client API (decoded once,
        // as the router reads it).
        return !$request->attributes->has('_route') && str_starts_with(rawurldecode($request->getPathInfo()), $this->prefix . '/');
    }

    /**
     * The client API's answer to anything thrown by a controller or an operation: the wiki API's refusals in the client
     * API's words, lock conflicts as `409 unavailable` / `partial` (REQ-RUNTIME-003 rule 6), the class only in the log
     * for the rest.
     */
    private function refusalFor(Throwable $throwable, Request $request): WikiClientApiException
    {
        if ($throwable instanceof WikiClientApiException) {
            return $throwable->status === Response::HTTP_NOT_FOUND ? $this->notFound($request) : $throwable;
        }
        if ($throwable instanceof WikiApiRefusal) {
            return $this->fromWikiApi($throwable, $request);
        }
        $hint = $this->lockConflictHint($throwable);
        if ($hint !== false) {
            $policy = $this->conflictPolicy ?? new ConflictResponsePolicy();
            $code   = ConflictCode::forRequest($request, $throwable);
            if (!$code->retrySafe()) {
                // Part of the write was stored: keep the idempotency claim, a retry replays this answer.
                WikiApiIdempotencyListener::keepClaim($request);
            }
            $this->logger->warning('Wiki client API: a write met a database lock conflict.', ['bundle' => 'nowo_wiki', 'exception_class' => $throwable::class]);

            return $this->conflict($code, $policy->status, $policy->headersFor($code, $hint));
        }
        if ($throwable instanceof HttpExceptionInterface && in_array($throwable->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED], true)) {
            return WikiClientApiException::notFound();
        }
        // The class only: a message may hold user data.
        $this->logger->error('Wiki client API: unexpected error.', ['bundle' => 'nowo_wiki', 'exception_class' => $throwable::class]);

        return new WikiClientApiException('server_error', Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    /**
     * The wiki API's refusal in the client API's words.
     */
    private function fromWikiApi(WikiApiRefusal $refusal, Request $request): WikiClientApiException
    {
        if ($refusal->afterCommit) {
            WikiApiRequestListener::markWroteAnyway($request);
        }
        $retry = ['Retry-After' => $refusal->headers['Retry-After'] ?? '1'];

        return match ($refusal->ecode) {
            'ACCESS_001', 'API_001'               => $this->notFound($request),
            'ACCESS_002', 'TOKEN_001', 'WIKI_002' => new WikiClientApiException('forbidden', Response::HTTP_FORBIDDEN),
            // Spec 281 FR-018: a plan without the wiki is the module lost, as the resolver's signal.
            'PLAN_001'                         => new WikiClientApiException('module_forbidden', Response::HTTP_FORBIDDEN, self::MODULE_FORBIDDEN_BODY),
            'PLAN_002'                         => new WikiClientApiException('plan_limit', Response::HTTP_FORBIDDEN, ['reason' => 'limit']),
            'INPUT_001'                        => new WikiClientApiException('invalid_json', Response::HTTP_BAD_REQUEST),
            'INPUT_002'                        => new WikiClientApiException('invalid_field', Response::HTTP_BAD_REQUEST, ['field' => $this->field($refusal->getMessage())]),
            'INPUT_003'                        => new WikiClientApiException('too_large', Response::HTTP_REQUEST_ENTITY_TOO_LARGE),
            'INPUT_005'                        => new WikiClientApiException('unsupported_media_type', Response::HTTP_UNSUPPORTED_MEDIA_TYPE),
            'RATE_001', 'RATE_002', 'RATE_003' => new WikiClientApiException('rate_limited', Response::HTTP_TOO_MANY_REQUESTS, [], $retry),
            'COMMENT_001'                      => new WikiClientApiException('comment_limit', Response::HTTP_UNPROCESSABLE_ENTITY),
            'COMMENT_002'                      => new WikiClientApiException('conflict', Response::HTTP_CONFLICT),
            'IDEMP_001'                        => new WikiClientApiException('idempotency_in_flight', Response::HTTP_CONFLICT, [], $retry),
            'IDEMP_002'                        => new WikiClientApiException('idempotency_mismatch', Response::HTTP_CONFLICT),
            'IDEMP_003'                        => new WikiClientApiException('invalid_field', Response::HTTP_BAD_REQUEST, ['field' => WikiApiIdempotencyListener::HEADER]),
            'IDEMP_004'                        => new WikiClientApiException('idempotency_unavailable', Response::HTTP_SERVICE_UNAVAILABLE, [], $retry),
            'AUDIT_001'                        => new WikiClientApiException('audit_unavailable', Response::HTTP_SERVICE_UNAVAILABLE),
            ConflictCode::RetrySafe->value     => $this->conflict(ConflictCode::RetrySafe, $refusal->status, $refusal->headers),
            ConflictCode::Committed->value     => $this->conflict(ConflictCode::Committed, $refusal->status, $refusal->headers),
            default                            => $this->byStatus($refusal->status),
        };
    }

    private function byStatus(int $status): WikiClientApiException
    {
        return match ($status) {
            Response::HTTP_FORBIDDEN => new WikiClientApiException('forbidden', Response::HTTP_FORBIDDEN),
            Response::HTTP_CONFLICT  => new WikiClientApiException('conflict', Response::HTTP_CONFLICT),
            default                  => new WikiClientApiException('server_error', Response::HTTP_INTERNAL_SERVER_ERROR),
        };
    }

    /**
     * `409 unavailable` (`code: CONFLICT_001`, `Retry-After`) or, after a partial commit, `409 partial` (`code:
     * CONFLICT_002`, no `Retry-After`: read again).
     *
     * @param array<string, string> $headers
     */
    private function conflict(ConflictCode $code, int $status, array $headers): WikiClientApiException
    {
        return $code->retrySafe()
            ? new WikiClientApiException('unavailable', $status, ['code' => $code->value], $headers)
            : new WikiClientApiException('partial', $status, ['code' => $code->value], $headers);
    }

    /**
     * The Retry-After hint (seconds; null: the policy's) of a lock conflict down the chain, or false when there is none.
     */
    private function lockConflictHint(Throwable $failure): int|false|null
    {
        for ($current = $failure; $current instanceof Throwable; $current = $current->getPrevious()) {
            if ($current instanceof TransientStorageFailure) {
                $hint = $current->retryAfterSeconds();

                return $hint !== null ? max(1, $hint) : null;
            }
            if ($current instanceof RetryableException) {
                return null;
            }
        }

        return false;
    }

    /** The field an `INPUT_002` refusal names (`Invalid field: <name>`). */
    private function field(string $message): ?string
    {
        return str_starts_with($message, 'Invalid field: ') ? substr($message, 15) : null;
    }

    /** Dispatches the `not_found` refusal of an authenticated call and answers it (probing leaves a trace). */
    private function notFound(Request $request): WikiClientApiException
    {
        $call = $request->attributes->get(WikiClientCall::ATTRIBUTE);
        if ($call instanceof WikiClientCall) {
            $this->events?->dispatch(new WikiClientApiDeniedEvent('not_found', $call->client->tokenId, $call->client->user->id, WikiClientAuthenticator::network($request->getClientIp())), WikiEvents::CLIENT_API_DENIED);
        }

        return WikiClientApiException::notFound();
    }

    /**
     * Every error answer of the client API carries `request_id`, the host's correlation id of this request (null without
     * one), also the authenticator's `401` and unknown paths.
     */
    private function addRequestId(Response $response): void
    {
        if ($response->getStatusCode() < 400 || !$response instanceof JsonResponse) {
            return;
        }
        $body = json_decode((string) $response->getContent(), true);
        if (!is_array($body) || ($body['ok'] ?? null) !== false || array_key_exists(WikiRequestCorrelation::FIELD, $body)) {
            return;
        }
        $body[WikiRequestCorrelation::FIELD] = $this->correlation?->requestId();
        $response->setData($body);
    }

    private function answer(WikiClientApiException $refusal): JsonResponse
    {
        return new JsonResponse($refusal->body(), $refusal->status, $refusal->headers);
    }
}
