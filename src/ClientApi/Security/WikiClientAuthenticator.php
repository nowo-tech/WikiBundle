<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi\Security;

use LogicException;
use Nowo\WikiBundle\Api\Hook\WikiApiRateLimiterInterface;
use Nowo\WikiBundle\Api\Value\WikiApiRateLimitState;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientPrincipalResolverInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientRequest;
use Nowo\WikiBundle\ClientApi\WikiClientApiException;
use Nowo\WikiBundle\ClientApi\WikiClientModuleForbiddenException;
use Nowo\WikiBundle\Event\WikiClientApiDeniedEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function filter_var;
use function is_int;
use function max;
use function preg_match;
use function rawurldecode;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strncasecmp;
use function substr;
use function time;
use function trim;

use const FILTER_VALIDATE_IP;

/**
 * 2.10.0 (client API v1): the stateless Symfony authenticator of the client API (`nowo_wiki.client_api.authenticator`).
 * The wiki's access checks and its per-viewer render read the security token, so the host adds this authenticator to a
 * stateless firewall on `^%nowo_wiki.client_api.prefix%/`, listed before any firewall matching the same path:
 *
 *     wiki_client: { pattern: '^/api/wiki-client/v1/', stateless: true, provider: …,
 *                    custom_authenticators: [nowo_wiki.client_api.authenticator],
 *                    entry_point: nowo_wiki.client_api.authenticator }
 *
 * In this order:
 *
 * 1. an IP whose failed-token budget (`api.hooks.rate_limiter`, `failedTokenState()`) is spent gets `429 rate_limited`
 *    with `Retry-After` before the resolver is asked;
 * 2. the Bearer token (at most {@see self::MAX_TOKEN_LENGTH} bytes; the `Authorization` header only, never the query
 *    string) goes to the host's {@see WikiClientPrincipalResolverInterface} **once**;
 * 3. the token's user becomes the security user and the principal is kept in the request attributes
 *    ({@see self::ATTRIBUTE}).
 *
 * Anything else (no token, unknown, expired, revoked, another family) answers `401 invalid_token` with
 * `WWW-Authenticate: Bearer`, never a redirect, counts a failed token for the IP (`registerFailedToken()`; a request
 * without an `Authorization` header is not counted) and dispatches {@see WikiClientApiDeniedEvent}. On `POST logout` a
 * token the resolver refuses answers the logout's `204` instead (nothing to revoke; counted and reported as
 * `logout_unknown_token`), so a retry after a lost answer is harmless and no answer tells a live token from a dead one. Cookies and sessions are never read. Stateless: nothing of a request is kept on the
 * service.
 */
final class WikiClientAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    /** Request attribute of the resolved principal. */
    public const ATTRIBUTE = '_nowo_wiki_client';

    /** Request attribute: the resolver signalled a lost wiki module with {@see WikiClientModuleForbiddenException}. */
    public const MODULE_FORBIDDEN = '_nowo_wiki_client_module_forbidden';

    /** Longest Bearer token passed to the resolver (bytes). */
    public const MAX_TOKEN_LENGTH = 4096;

    /** The denied-event reason of a logout whose token the resolver refused (answered 204, nothing revoked). */
    public const REASON_LOGOUT_UNKNOWN_TOKEN = 'logout_unknown_token';

    /** The message of a logout whose token the resolver refused. */
    private const NOTHING_TO_REVOKE = 'nothing_to_revoke';

    /** Longest context header passed on (bytes); a longer one is `invalid_context` later. */
    public const MAX_CONTEXT_LENGTH = 128;

    /** The message of a request from an IP whose failed-token budget is spent. */
    private const RATE_LIMITED = 'rate_limited';

    /** Request attribute of the spent failed-token budget. */
    private const RATE_STATE = '_nowo_wiki_client_failed_tokens';

    public function __construct(
        private readonly WikiClientPrincipalResolverInterface $resolver,
        private readonly WikiApiRateLimiterInterface $rateLimiter,
        private readonly string $prefix,
        private readonly string $contextHeader = 'X-Beacon-Context',
        private readonly ?EventDispatcherInterface $events = null,
    ) {
    }

    public function supports(Request $request): bool
    {
        // The matched route decides; without one, the path decoded once, as the router and the firewall read it.
        return $request->attributes->has(WikiClientApiListener::ROUTE_SCOPE) || str_starts_with(rawurldecode($request->getPathInfo()), $this->prefix . '/');
    }

    public function authenticate(Request $request): SelfValidatingPassport
    {
        $state = $this->rateLimiter->failedTokenState((string) $request->getClientIp());
        if (!$state->accepted) {
            $request->attributes->set(self::RATE_STATE, $state);

            throw new CustomUserMessageAuthenticationException(self::RATE_LIMITED);
        }
        $bearer = self::bearer($request);
        if ($bearer === null) {
            // A malformed credential (not Bearer, blank, too long) counts as a failed token; no header at all does not.
            if ($request->headers->has('Authorization')) {
                // @igor-ignore - Failed-token counter is meant to persist across requests (host rate limiter storage).
                $this->rateLimiter->registerFailedToken((string) $request->getClientIp());
            }

            throw new CustomUserMessageAuthenticationException('invalid_token');
        }
        $header = $request->headers->get($this->contextHeader);
        try {
            $principal = $this->resolver->resolve($bearer, new WikiClientRequest(
                $request->getClientIp(),
                $header === null ? null : substr($header, 0, self::MAX_CONTEXT_LENGTH),
                $request->getPathInfo(),
                $request->getMethod(),
            ));
        } catch (WikiClientModuleForbiddenException $forbidden) {
            // A valid token whose person lost the wiki: the listener answers 403 module_forbidden after the token budget.
            $principal = $forbidden->principal;
            $request->attributes->set(self::MODULE_FORBIDDEN, true);
        } catch (WikiClientApiException $refusal) {
            // The resolver's own budget (its token-lookup limiter): 429 + Retry-After is the one refusal it may answer.
            if ($refusal->status !== Response::HTTP_TOO_MANY_REQUESTS) {
                throw new LogicException('A wiki client principal resolver may only throw a 429 WikiClientApiException.', 0, $refusal);
            }
            $retryAfter = $refusal->headers['Retry-After'] ?? '';
            $request->attributes->set(self::RATE_STATE, preg_match('/^\d{1,9}$/D', $retryAfter) === 1 ? max(1, (int) $retryAfter) : 1);

            throw new CustomUserMessageAuthenticationException(self::RATE_LIMITED, [], 0, $refusal);
        }
        if (!$principal instanceof WikiClientPrincipal) {
            // @igor-ignore - Failed-token counter is meant to persist across requests (host rate limiter storage).
            $this->rateLimiter->registerFailedToken((string) $request->getClientIp());

            // A logout with an unknown, expired or revoked token answers the same 204 as a real one (never an oracle).
            throw new CustomUserMessageAuthenticationException($request->attributes->get(WikiClientApiListener::ROUTE_SCOPE) === WikiClientApiListener::NO_SCOPE ? self::NOTHING_TO_REVOKE : 'invalid_token');
        }
        $user = WikiUserRefs::securityUser($principal->user);
        $request->attributes->set(self::ATTRIBUTE, $principal);

        // @igor-ignore - The loader runs once, now, for this request's passport; nothing keeps it.
        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn (): UserInterface => $user));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $request->attributes->remove(self::ATTRIBUTE);
        $request->attributes->remove(self::MODULE_FORBIDDEN);
        $network = self::network($request->getClientIp());
        $state   = $request->attributes->get(self::RATE_STATE);
        $request->attributes->remove(self::RATE_STATE);
        if ($state instanceof WikiApiRateLimitState || is_int($state)) {
            // The IP's failed-token budget (a state), or the resolver's own 429 (its Retry-After in seconds).
            $this->events?->dispatch(new WikiClientApiDeniedEvent(self::RATE_LIMITED, null, null, $network), WikiEvents::CLIENT_API_DENIED);
            $refusal = new WikiClientApiException(self::RATE_LIMITED, Response::HTTP_TOO_MANY_REQUESTS, [], ['Retry-After' => (string) (is_int($state) ? $state : max(1, $state->resetAt - time()))]);

            return new JsonResponse($refusal->body(), $refusal->status, $refusal->headers + ['Cache-Control' => 'no-store, private']);
        }
        if ($exception->getMessageKey() === self::NOTHING_TO_REVOKE) {
            // Nothing to sign out: the same 204, counted against the IP above and reported, so probing is visible.
            $this->events?->dispatch(new WikiClientApiDeniedEvent(self::REASON_LOGOUT_UNKNOWN_TOKEN, null, null, $network), WikiEvents::CLIENT_API_DENIED);

            return self::signedOut();
        }
        $this->events?->dispatch(new WikiClientApiDeniedEvent('invalid_token', null, null, $network), WikiEvents::CLIENT_API_DENIED);

        return self::invalidToken();
    }

    public function start(Request $request, ?AuthenticationException $authException = null): JsonResponse
    {
        return self::invalidToken();
    }

    /** The answer of `POST logout`: `204` with no body. */
    public static function signedOut(): Response
    {
        return new Response(null, Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** `401 invalid_token` with `WWW-Authenticate: Bearer`. */
    public static function invalidToken(): JsonResponse
    {
        $refusal = new WikiClientApiException('invalid_token', Response::HTTP_UNAUTHORIZED, [], ['WWW-Authenticate' => 'Bearer error="invalid_token"']);

        return new JsonResponse($refusal->body(), $refusal->status, $refusal->headers + ['Cache-Control' => 'no-store, private']);
    }

    /** The plain Bearer token: null when absent, blank or longer than {@see self::MAX_TOKEN_LENGTH}. */
    public static function bearer(Request $request): ?string
    {
        $header = (string) $request->headers->get('Authorization', '');
        if (strncasecmp($header, 'Bearer ', 7) !== 0) {
            return null;
        }
        $token = trim(substr($header, 7));

        return $token === '' || strlen($token) > self::MAX_TOKEN_LENGTH ? null : $token;
    }

    /** The network of an IP for the refusal events: IPv4 /24, IPv6 /64; null when unknown. */
    public static function network(?string $ip): ?string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return str_contains($ip, ':') ? IpUtils::anonymize($ip, 0, 8) . '/64' : IpUtils::anonymize($ip, 1) . '/24';
    }
}
