<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Doctrine\DBAL\Connection;
use Nowo\TransactionDoctrine\TransientFailureKind;
use Nowo\TransactionDoctrine\WriteUnit\ConcurrencyConflict;
use Nowo\WikiBundle\Api\Security\WikiApiIdempotencyListener;
use Nowo\WikiBundle\Event\WikiClientApiDeniedEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Tests\Api\App\ApiAuditRecorder;
use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Client API writes: `Idempotency-Key`, lock conflicts (409 + `Retry-After`, CONFLICT_001 / CONFLICT_002), the
 * resolver's 429, and the logout forgetting the token's kept answers.
 */
final class ClientApiWriteSafetyTest extends ClientApiTestCase
{
    public function testARetryWithTheSameKeyReplaysTheAnswer(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $path = '/wikis/eng/pages/' . $page->getId() . '/threads';

        $first  = $this->client('POST', $path, body: ['body' => 'Once'], headers: ['Idempotency-Key' => 'k-1']);
        $replay = $this->client('POST', $path, body: ['body' => 'Once'], headers: ['Idempotency-Key' => 'k-1']);

        self::assertSame(201, $first->getStatusCode());
        self::assertSame('true', $replay->headers->get('Idempotency-Replayed'));
        self::assertSame((string) $first->getContent(), (string) $replay->getContent());
        self::assertCount(1, $this->json($this->client('GET', $path))['threads']);
        self::assertCount(1, ApiAuditRecorder::$events);
        $this->assertClientError($this->client('POST', $path, body: ['body' => 'Other'], headers: ['Idempotency-Key' => 'k-1']), 409, 'idempotency_mismatch');
        $this->assertClientError($this->client('POST', $path, body: ['body' => 'x'], headers: ['Idempotency-Key' => '']), 400, 'invalid_field');
    }

    public function testLockConflicts(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $path = '/wikis/eng/pages/' . $page->getId() . '/threads';
        $fail = static function (bool $committed): void {
            ApiTestHost::$raceOnView = static function () use ($committed): never {
                throw new ConcurrencyConflict(2, TransientFailureKind::Deadlock, null, new RuntimeException('SQL secret'), $committed);
            };
        };

        $fail(false);
        $open = $this->client('POST', $path, body: ['body' => 'x'], headers: ['Idempotency-Key' => 'k-u']);
        $this->assertClientError($open, 409, 'unavailable');
        self::assertSame('CONFLICT_001', $this->json($open)['code']);
        self::assertSame('1', $open->headers->get('Retry-After'));
        self::assertStringNotContainsString('SQL secret', (string) $open->getContent());
        // Not committed: the claim was released, the same key runs.
        self::assertSame(201, $this->client('POST', $path, body: ['body' => 'x'], headers: ['Idempotency-Key' => 'k-u'])->getStatusCode());

        $fail(true);
        $partial = $this->client('POST', $path, body: ['body' => 'y'], headers: ['Idempotency-Key' => 'k-c']);
        $this->assertClientError($partial, 409, 'partial');
        self::assertSame('CONFLICT_002', $this->json($partial)['code']);
        self::assertNull($partial->headers->get('Retry-After'));
        // Committed: the claim is kept, the retry replays the 409.
        $retry = $this->client('POST', $path, body: ['body' => 'y'], headers: ['Idempotency-Key' => 'k-c']);
        self::assertSame(409, $retry->getStatusCode());
        self::assertSame('true', $retry->headers->get('Idempotency-Replayed'));
    }

    public function testTheResolversOwn429(): void
    {
        $denied     = [];
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(WikiEvents::CLIENT_API_DENIED, static function (WikiClientApiDeniedEvent $event) use (&$denied): void {
            $denied[] = $event->reason;
        });

        foreach (['30' => '30', '' => '1', 'soon' => '1', '0' => '1'] as $sent => $answered) {
            ApiClientHost::$resolverRetryAfter = (string) $sent;
            $response                          = $this->client('GET', '/wikis');
            $this->assertClientError($response, 429, 'rate_limited');
            self::assertSame($answered, $response->headers->get('Retry-After'), (string) $sent);
        }
        self::assertSame(['rate_limited', 'rate_limited', 'rate_limited', 'rate_limited'], $denied);
        self::assertSame([], ApiTestHost::$failedIps);

        ApiClientHost::$resolverRetryAfter = null;
        ApiClientHost::$resolverMisbehaves = true;
        $this->assertClientError($this->client('GET', '/wikis'), 500, 'server_error');
    }

    public function testLogoutForgetsTheTokensKeptAnswers(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        self::assertSame(201, $this->client('POST', '/wikis/eng/pages/' . $page->getId() . '/threads', body: ['body' => 'x'], headers: ['Idempotency-Key' => 'k-1'])->getStatusCode());
        self::assertSame(201, $this->client('POST', '/wikis/eng/pages/' . $page->getId() . '/threads', body: ['body' => 'z'], headers: ['Idempotency-Key' => 'k-2'])->getStatusCode());
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $count = static fn (): int => (int) $connection->fetchOne('SELECT COUNT(*) FROM wiki_api_idempotency');
        self::assertSame(2, $count());

        self::assertSame(204, $this->client('POST', '/logout')->getStatusCode());

        self::assertSame(0, $count());
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM wiki_api_idempotency WHERE scope = ?', [WikiApiIdempotencyListener::scopeOfToken(ApiClientHost::$revoked[0])]));
    }
}
