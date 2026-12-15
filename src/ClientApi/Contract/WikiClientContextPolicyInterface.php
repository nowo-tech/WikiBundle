<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\ClientApi\Contract;

use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\ClientApi\Model\WikiClientContext;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;

/**
 * 2.10.0 (client API v1): the tenant of a client API request, named by the client in the context header
 * (`client_api.context_header`, `X-Beacon-Context` by default) or bound to the token, and checked on every request — the
 * task board's client context policy, with the wiki API's *where*. Required: without it the client API does not build.
 * The bundle never stores the context in a service and never changes the person's web context.
 *
 * Every method is called per request: answer from current data (a membership revoked a second ago is refused now).
 */
interface WikiClientContextPolicyInterface
{
    /**
     * The contexts the person may use now (`GET me`, the context switcher), in display order.
     *
     * @return list<WikiClientContext>
     */
    public function contextsFor(WikiClientPrincipal $principal): array;

    /**
     * Whether the person may use the context now. The key was matched against {@see WikiClientPrincipal::KEY_PATTERN};
     * answer for this exact key only. False answers 403 `context_forbidden` (the same answer as an unknown context).
     */
    public function allows(WikiClientPrincipal $principal, string $contextKey): bool;

    /**
     * The owners (and, optionally, wikis) of the context, as the wiki API reads them: typically
     * `WikiApiWhere::limitedTo($ownerKeys, $wikiSlugs)` (`personal` → the person's own owner key, `org:<uuid>` → the
     * organisation's owner keys and its projects' keys). A restricted wiki is reached only when its slug is named. Never
     * `WikiApiWhere::everything()`: one context never reaches another's wikis (the API answers 500 `server_error`, fail
     * closed).
     */
    public function whereFor(WikiClientPrincipal $principal, string $contextKey): WikiApiWhere;
}
