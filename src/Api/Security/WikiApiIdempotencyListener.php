<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Api\Security;

use DateTimeImmutable;
use JsonException;
use Nowo\TransactionDoctrine\ConflictCode;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Nowo\WikiBundle\Api\Hook\WikiApiIdempotencyStoreInterface;
use Nowo\WikiBundle\Api\Value\WikiApiIdempotencyOutcome;
use Nowo\WikiBundle\Api\WikiApiPrincipal;
use Nowo\WikiBundle\Api\WikiApiRefusal;
use Nowo\WikiBundle\ClientApi\WikiClientCall;
use Nowo\WikiBundle\Correlation\WikiRequestCorrelation;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

use function array_is_list;
use function hash;
use function hash_file;
use function http_build_query;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function strlen;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 1.24 (spec 218 FR-032): a write sent with `Idempotency-Key` and retried within 24 hours gets its first successful answer
 * again, without running twice. Keys are scoped to the token. The same key with another request is 409 `IDEMP_002`; while
 * the first one runs, 409 `IDEMP_001`. A refusal or an error is not kept, so a retry is decided afresh. A replay goes
 * through the whole pipeline first, and answers 404 once the token no longer reaches what the write touched.
 */
final readonly class WikiApiIdempotencyListener implements EventSubscriberInterface
{
    public const HEADER = 'Idempotency-Key';

    public const TTL_SECONDS = 86400;

    private const CLAIM = '_nowo_wiki_api_idempotency';

    private const TARGET = '_nowo_wiki_api_target';

    private const WRITES = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private WikiApiIdempotencyStoreInterface $store,
        private WikiApiGuard $guard,
        private LoggerInterface $logger = new NullLogger(),
        // 2.2: a replayed error answer carries the id of the retry, not the stored one
        private ?WikiRequestCorrelation $correlation = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => ['onController', -8],
            // Before the pipeline's own response listener: the rate headers are added to a replay too.
            KernelEvents::RESPONSE => ['onResponse', 8],
        ];
    }

    /** What the write touched, for a replay's access check: the controller tells it once the operation ran. */
    public static function target(Request $request, string $wikiSlug, ?string $pageId): void
    {
        $request->attributes->set(self::TARGET, [$wikiSlug, $pageId]);
    }

    /**
     * A write that already committed (a `ConcurrencyConflict` with `committed: true`) is answered by a listener that runs
     * before the controller could tell what it touched: keeps the claim (a retry replays the stored answer instead of
     * writing again) and takes the wiki from the route, so that the replay passes its access check.
     */
    public static function keepClaim(Request $request): void
    {
        WikiApiRequestListener::markWroteAnyway($request);
        $wiki = $request->attributes->get('wiki');
        if (!$request->attributes->has(self::TARGET) && is_string($wiki) && $wiki !== '') {
            self::target($request, $wiki, null);
        }
    }

    /** The scope of a token's keys in the store (Beacon forgets it on revocation and erasure). */
    public static function scope(WikiApiPrincipal $principal): string
    {
        return self::scopeOfToken($principal->tokenId);
    }

    /** 2.10.0: the scope of a token by its id (the client API's logout forgets it once the token is revoked). */
    public static function scopeOfToken(string $tokenId): string
    {
        return hash('sha256', 'nowo-wiki-api|' . $tokenId);
    }

    /**
     * @throws WikiApiRefusal
     */
    public function onController(ControllerEvent $event): void
    {
        $request   = $event->getRequest();
        $principal = $event->isMainRequest() && in_array($request->getMethod(), self::WRITES, true) && $request->headers->has(self::HEADER) ? $this->principalOf($request) : null;
        if (!$principal instanceof WikiApiPrincipal) {
            return;
        }
        $key = (string) $request->headers->get(self::HEADER);
        if ($key === '' || strlen($key) > 255) {
            throw new WikiApiRefusal(400, 'IDEMP_003', 'Invalid Idempotency-Key');
        }
        $scope   = self::scope($principal);
        $keyHash = hash('sha256', $key);

        try {
            $claim = $this->store->claim($scope, $keyHash, $this->fingerprint($request), new DateTimeImmutable('+' . self::TTL_SECONDS . ' seconds'));
        } catch (Throwable $failure) {
            $this->logger->error('Wiki API: the idempotency store failed.', ['bundle' => 'nowo_wiki', 'exception_class' => $failure::class]);

            // 1.37 (Beacon spec 239): a 503 always tells when to retry.
            throw new WikiApiRefusal(503, 'IDEMP_004', 'Idempotency is not available', [], ['Retry-After' => '1']);
        }

        match ($claim->outcome) {
            WikiApiIdempotencyOutcome::Claimed   => $request->attributes->set(self::CLAIM, [$scope, $keyHash]),
            WikiApiIdempotencyOutcome::InFlight  => throw new WikiApiRefusal(409, 'IDEMP_001', 'A request with this key is still running', [], ['Retry-After' => '1']),
            WikiApiIdempotencyOutcome::Mismatch  => throw new WikiApiRefusal(409, 'IDEMP_002', 'This key was used for another request'),
            WikiApiIdempotencyOutcome::Completed => $this->replay($event, $principal, $claim->status ?? 200, (string) $claim->body, $claim->wikiSlug, $claim->pageId),
        };
    }

    /**
     * The principal a write's key is scoped to: the REST API's, or (2.10.0) the client API's read principal (the same
     * token id, so `forget()` on revocation drops both APIs' answers); null on any other route.
     */
    private function principalOf(Request $request): ?WikiApiPrincipal
    {
        if ($request->attributes->getBoolean(WikiApiRequestListener::ROUTE_FLAG)) {
            return WikiApiRequestListener::principalOf($request);
        }
        $call = $request->attributes->get(WikiClientCall::ATTRIBUTE);

        return $call instanceof WikiClientCall ? $call->principal : null;
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $claim   = $request->attributes->get(self::CLAIM);
        if (!$event->isMainRequest() || !is_array($claim)) {
            return;
        }
        [$scope, $keyHash] = $claim;
        $response          = $event->getResponse();
        try {
            // A write stored before its refusal (audit IF-L8) keeps its claim: a retry replays, never runs it again.
            if ($response->isSuccessful() || WikiApiRequestListener::wroteAnyway($request)) {
                $target              = $request->attributes->get(self::TARGET);
                [$wikiSlug, $pageId] = is_array($target) ? $target : [null, null];
                $this->store->complete($scope, $keyHash, $response->getStatusCode(), (string) $response->getContent(), $wikiSlug, $pageId);
            } else {
                $this->store->release($scope, $keyHash);
            }
        } catch (Throwable $failure) {
            // The write is done; a retry of the same key then answers 409 until the claim is taken over.
            $this->logger->error('Wiki API: the idempotency store failed to keep an answer.', ['bundle' => 'nowo_wiki', 'exception_class' => $failure::class]);
        }
    }

    /**
     * @throws WikiApiRefusal
     */
    private function replay(ControllerEvent $event, WikiApiPrincipal $principal, int $status, string $body, ?string $wikiSlug, ?string $pageId): void
    {
        // The token must still reach what the write touched: the wiki, and the page with every ancestor. An answer that
        // names no wiki is not replayed (fail closed).
        $wiki = $this->guard->wiki($principal, $wikiSlug ?? throw WikiApiRefusal::notFound());
        if ($pageId !== null) {
            $this->guard->page($principal, $wiki, $pageId, true);
        }
        $headers = ['Content-Type' => 'application/json', 'Idempotency-Replayed' => 'true'] + $this->conflictHeader($body);
        $body    = $this->restamp($status, $body);
        $event->setController(static fn (): Response => new Response($body, $status, $headers));
    }

    /**
     * 2.2 (spec 004): a stored error answer (a committed conflict) holds the `request_id` of the request that
     * stored it. The replay answers the retry, so that id is replaced by the retry's own (or dropped when it has none).
     */
    private function restamp(int $status, string $body): string
    {
        $decoded = $status >= 400 ? json_decode($body, true) : null;
        if (!is_array($decoded)) {
            return $body;
        }

        return (string) (new JsonResponse(($this->correlation ?? new WikiRequestCorrelation())->stamp($decoded)))->getContent();
    }

    /**
     * 1.48 (REQ-RUNTIME-003 rule 6): a replayed lock-conflict answer keeps its `X-Conflict-Code`. Only a committed
     * conflict (`CONFLICT_002`) keeps its claim, so only that code is ever replayed; no `Retry-After` either way.
     *
     * @return array<string, string>
     */
    private function conflictHeader(string $body): array
    {
        // Not JSON (null): nothing to carry.
        $decoded = json_decode($body, true);

        return is_array($decoded) && ($decoded['ECODE'] ?? null) === ConflictCode::COMMITTED
            ? [ConflictResponsePolicy::CODE_HEADER => ConflictCode::COMMITTED]
            : [];
    }

    /** Method, path, query and the body with its keys sorted, so that the same JSON written another way is the same request. */
    private function fingerprint(Request $request): string
    {
        $content = (string) $request->getContent();
        try {
            $decoded = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
            $content = (string) json_encode($this->sorted($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            // Not JSON: compared as sent.
        }
        // An upload is part of the request: its bytes, its name and its type.
        foreach ($request->files->all() as $name => $file) {
            if ($file instanceof UploadedFile) {
                $content .= "\n" . $name . ':' . hash_file('sha256', $file->getPathname()) . ':' . hash('sha256', $file->getClientOriginalName() . "\0" . $file->getClientMimeType());
            }
        }
        $query = $this->sorted($request->query->all());

        return hash('sha256', $request->getMethod() . "\n" . $request->getPathInfo() . "\n" . http_build_query(is_array($query) ? $query : []) . "\n" . $content);
    }

    private function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->sorted($item);
        }

        return $value;
    }
}
