<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\ClientApi;

use Doctrine\DBAL\Exception\RetryableException;
use Nowo\WikiBundle\Api\Hook\WikiApiRateLimiterInterface;
use Nowo\WikiBundle\Api\Value\WikiApiRateLimitState;
use Nowo\WikiBundle\Api\WikiApiRefusal;
use Nowo\WikiBundle\ClientApi\Contract\WikiClientContextPolicyInterface;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\Security\WikiClientApiListener;
use Nowo\WikiBundle\ClientApi\Security\WikiClientAuthenticator;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Security\WikiTokenGuard;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\UnexpectedSessionUsageException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Throwable;

use function json_decode;

/**
 * The client API listener's edges the end-to-end tests do not reach: the refusal table, the lock-conflict chain, a
 * session-bound token storage, sub-requests and answers that already carry a request id.
 */
final class WikiClientApiListenerTest extends TestCase
{
    /**
     * @return iterable<string, array{0: WikiApiRefusal, 1: int, 2: string}>
     */
    public static function refusals(): iterable
    {
        yield 'plan limit' => [new WikiApiRefusal(403, 'PLAN_002', 'x'), 403, 'plan_limit'];
        yield 'json' => [new WikiApiRefusal(400, 'INPUT_001', 'x'), 400, 'invalid_json'];
        yield 'too large' => [new WikiApiRefusal(413, 'INPUT_003', 'x'), 413, 'too_large'];
        yield 'rate' => [new WikiApiRefusal(429, 'RATE_002', 'x', [], ['Retry-After' => '7']), 429, 'rate_limited'];
        yield 'comment limit' => [new WikiApiRefusal(422, 'COMMENT_001', 'x'), 422, 'comment_limit'];
        yield 'comment conflict' => [new WikiApiRefusal(409, 'COMMENT_002', 'x'), 409, 'conflict'];
        yield 'in flight' => [new WikiApiRefusal(409, 'IDEMP_001', 'x'), 409, 'idempotency_in_flight'];
        yield 'bad key' => [new WikiApiRefusal(400, 'IDEMP_003', 'x'), 400, 'invalid_field'];
        yield 'store down' => [new WikiApiRefusal(503, 'IDEMP_004', 'x'), 503, 'idempotency_unavailable'];
        yield 'audit down' => [new WikiApiRefusal(503, 'AUDIT_001', 'x'), 503, 'audit_unavailable'];
        yield 'retry-safe conflict' => [new WikiApiRefusal(409, 'CONFLICT_001', 'x', [], ['Retry-After' => '1']), 409, 'unavailable'];
        yield 'committed conflict' => [new WikiApiRefusal(409, 'CONFLICT_002', 'x', [], [], true), 409, 'partial'];
        yield 'other 403' => [new WikiApiRefusal(403, 'ROLE_009', 'x'), 403, 'forbidden'];
        yield 'other 409' => [new WikiApiRefusal(409, 'PAGE_009', 'x'), 409, 'conflict'];
        yield 'other status' => [new WikiApiRefusal(418, 'TEA_001', 'x'), 500, 'server_error'];
    }

    #[DataProvider('refusals')]
    public function testTheRefusalTable(WikiApiRefusal $refusal, int $status, string $error): void
    {
        $event = $this->exception($refusal);

        $this->listener()->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($error, json_decode((string) $response->getContent(), true)['error']);
    }

    public function testARetryableDriverErrorIsA409WithoutAHint(): void
    {
        $retryable = new class('deadlock') extends RuntimeException implements RetryableException {};
        $event     = $this->exception(new RuntimeException('wrapped', 0, $retryable));

        $this->listener()->onException($event);

        self::assertSame(409, $event->getResponse()?->getStatusCode());
    }

    public function testSubRequestsAndOtherRoutesAreLeftAlone(): void
    {
        $sub = new ExceptionEvent($this->createStub(HttpKernelInterface::class), $this->clientRequest(), HttpKernelInterface::SUB_REQUEST, new RuntimeException('x'));
        $this->listener()->onException($sub);
        self::assertNull($sub->getResponse());

        $other = new ExceptionEvent($this->createStub(HttpKernelInterface::class), Request::create('/elsewhere'), HttpKernelInterface::MAIN_REQUEST, new RuntimeException('x'));
        $this->listener()->onException($other);
        self::assertNull($other->getResponse());
    }

    public function testASessionBoundTokenStorageFailsClosed(): void
    {
        $storage = $this->createStub(TokenStorageInterface::class);
        $storage->method('getToken')->willThrowException(new UnexpectedSessionUsageException());
        $request = $this->clientRequest();
        $request->attributes->set(WikiClientAuthenticator::ATTRIBUTE, new WikiClientPrincipal(WikiUserRefs::fromUser(new TestUserEntity('u-1')), [WikiClientPrincipal::SCOPE_READ], 'wct-1'));
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        $this->listener($storage)->onRequest($event);

        self::assertSame(500, $event->getResponse()?->getStatusCode());
    }

    public function testTheAnswerHeadersAndTheRequestId(): void
    {
        $request  = $this->clientRequest();
        $response = new JsonResponse(['ok' => false, 'error' => 'x', 'request_id' => 'kept'], 403);
        $response->headers->setCookie(Cookie::create('sid', 'v'));
        $request->attributes->set('_nowo_wiki_client_rate_limit', new WikiApiRateLimitState(true, 10, 9, 99));
        $this->listener()->onResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertSame([], $response->headers->getCookies());
        self::assertSame('kept', json_decode((string) $response->getContent(), true)['request_id']);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));

        $plain = new Response('nope', 500);
        $this->listener()->onResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $plain));
        self::assertSame('nope', $plain->getContent());
    }

    private function clientRequest(): Request
    {
        $request = Request::create('/api/wiki-client/v1/wikis');
        $request->attributes->set(WikiClientApiListener::ROUTE_SCOPE, [WikiClientPrincipal::SCOPE_READ]);

        return $request;
    }

    private function exception(Throwable $throwable): ExceptionEvent
    {
        return new ExceptionEvent($this->createStub(HttpKernelInterface::class), $this->clientRequest(), HttpKernelInterface::MAIN_REQUEST, $throwable);
    }

    private function listener(?TokenStorageInterface $storage = null): WikiClientApiListener
    {
        $storage ??= $this->createStub(TokenStorageInterface::class);

        return new WikiClientApiListener(
            $this->createStub(WikiClientContextPolicyInterface::class),
            $this->createStub(WikiAccessCheckerInterface::class),
            $storage,
            new WikiTokenGuard(new RequestStack()),
            $this->createStub(WikiApiRateLimiterInterface::class),
            '/api/wiki-client/v1',
        );
    }
}
