<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Transaction;

use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponseContext;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponseFormatterInterface;
use Nowo\WikiBundle\Api\Security\WikiApiIdempotencyListener;
use Nowo\WikiBundle\Api\Security\WikiApiRequestListener;
use Nowo\WikiBundle\ClientApi\Security\WikiClientApiListener;
use Nowo\WikiBundle\Correlation\WikiRequestCorrelation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 1.42: shapes the lock-conflict answer of nowo-tech/transaction-doctrine's responder for the wiki's own routes.
 *
 * A host that lists wiki routes in `nowo_transaction_doctrine.controller_routes` gets the wiki's JSON instead of the
 * library's `{"error": "concurrency_conflict"}`: the REST API answers `{"err", "ECODE": "CONFLICT_001" | "CONFLICT_002"}`
 * (1.48, was `SERVER_002`), the internal JSON endpoints `{"error": "unavailable", "code": "CONFLICT_00x"}`, the client API
 * (2.10.0) `{"ok": false, "error": "unavailable" | "partial", "code", "request_id"}`. The code is
 * the responder's request-level one (REQ-RUNTIME-003 rule 6); the status, `Retry-After` (none for `CONFLICT_002`),
 * `X-Conflict-Code` and `Cache-Control` stay the responder's. The wiki's requests are recognised the way {@see WikiStorageFailureSubscriber}
 * does; the HTML pages and every other request fall through (`null`).
 *
 * Stateless.
 */
final readonly class WikiStorageFailureConflictFormatter implements ConflictResponseFormatterInterface
{
    public function __construct(private ?WikiRequestCorrelation $correlation = null)
    {
    }

    public function format(Request $request, ConflictResponseContext $context): ?Response
    {
        if ($request->attributes->getBoolean(WikiApiRequestListener::ROUTE_FLAG)) {
            if (!$context->code->retrySafe()) {
                // Audit SR-WK-I2: keep the idempotency claim, a retry of the same key replays this answer.
                WikiApiIdempotencyListener::keepClaim($request);
            }

            $body = ['err' => $context->message, 'ECODE' => $context->code->value];
            $id   = $this->correlation?->requestId();
            if ($id !== null) {
                $body[WikiRequestCorrelation::FIELD] = $id; // 2.2 (spec 004)
            }

            return new JsonResponse($body, $context->status);
        }
        if ($request->attributes->has(WikiClientApiListener::ROUTE_SCOPE)) {
            // 2.10.0: the client API's shape (`unavailable` / `partial` with the code); the claim kept as above.
            if (!$context->code->retrySafe()) {
                WikiApiIdempotencyListener::keepClaim($request);
            }

            return new JsonResponse(['ok' => false, 'error' => $context->code->retrySafe() ? 'unavailable' : 'partial', 'code' => $context->code->value, WikiRequestCorrelation::FIELD => $this->correlation?->requestId()], $context->status);
        }
        if (WikiStorageFailureSubscriber::isWikiRequest($request) && WikiStorageFailureSubscriber::wantsJson($request)) {
            // Audit SR-WK-I1: the subscriber's JSON answer sets nosniff too.
            return new JsonResponse(['error' => 'unavailable', 'code' => $context->code->value], $context->status, ['X-Content-Type-Options' => 'nosniff']);
        }

        return null;
    }
}
