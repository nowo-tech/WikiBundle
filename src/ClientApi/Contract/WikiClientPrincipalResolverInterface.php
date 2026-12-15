<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi\Contract;

use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\Model\WikiClientRequest;
use Nowo\WikiBundle\ClientApi\WikiClientApiException;
use Nowo\WikiBundle\ClientApi\WikiClientModuleForbiddenException;
use SensitiveParameter;

/**
 * 2.10.0 (client API v1, Beacon spec 281 D1): who a Bearer token of the client API belongs to — the same contract as the
 * task board's and chat's client principal resolvers. The wiki issues and stores no token: the host plugs in its own
 * (device-flow tokens of a `wiki` client family), and the client API is off until it does
 * (`client_api.principal_resolver`).
 *
 * Called once per request by the bundle's authenticator (`nowo_wiki.client_api.authenticator`), before any wiki data is
 * read, with the token as sent (at most 4096 bytes). Resolve it on every call: never cache a principal across requests
 * (FrankenPHP worker mode, kernel reset false), so a revoked token, a disabled account or a lost membership is refused on
 * the next request. Compare the token in constant time (store a hash). Return null for an unknown, expired or revoked
 * token, for a token of another client family (a `tasks` or `chat` token), and for a disabled or anonymised account: the
 * API answers 401 `invalid_token`.
 *
 * For a valid token whose person lost the wiki module (a plan without it, a capability the host removed), throw
 * {@see WikiClientModuleForbiddenException} with the principal instead: the API answers `403 module_forbidden`
 * (`module: wiki`, no `WWW-Authenticate`), so the client hides the module and keeps its session. Throw it only after the
 * token validated (never for an unknown token: that would be an oracle).
 *
 * A resolver with a limiter of its own (token lookups per IP or per token) may throw a {@see WikiClientApiException} with
 * status 429 and a `Retry-After` header in seconds: the API answers `429 rate_limited` with that `Retry-After` (1 when
 * missing or not a number) and dispatches `WikiClientApiDeniedEvent` (`rate_limited`). Any other status thrown is a host
 * error (500).
 */
interface WikiClientPrincipalResolverInterface
{
    /**
     * @param string $bearer the token as sent after `Bearer ` (trimmed, never empty, at most 4096 bytes)
     * @param WikiClientRequest $request the request (no header but the context header, no cookie, no body)
     *
     * @throws WikiClientModuleForbiddenException the token is valid, but the wiki is closed to its person now
     * @throws WikiClientApiException 429 with `Retry-After`: the resolver's own budget is spent
     *
     * @return WikiClientPrincipal|null the principal; null when the token is not a valid wiki client token now
     */
    public function resolve(#[SensitiveParameter] string $bearer, WikiClientRequest $request): ?WikiClientPrincipal;
}
