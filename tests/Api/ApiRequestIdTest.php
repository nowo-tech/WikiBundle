<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\TransactionDoctrine\TransientFailureKind;
use Nowo\TransactionDoctrine\WriteUnit\ConcurrencyConflict;
use Nowo\WikiBundle\Tests\Api\App\ApiCorrelationProvider;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use RuntimeException;

/**
 * 2.2 (spec 004): the API's error bodies carry `request_id`, read from the host's `CorrelationIdProviderInterface`
 * at the time of each answer. One kernel serves every request here (the client does not reboot: worker mode, no reset),
 * so a request must never see the id of the one before it.
 */
final class ApiRequestIdTest extends ApiTestCase
{
    public function testARefusalCarriesTheHostsRequestId(): void
    {
        ApiCorrelationProvider::$currentId = 'req-0001';

        $unauthenticated = $this->call('GET', '/wikis/eng', null);
        $this->assertRefusal($unauthenticated, 401, 'OAUTH_017');
        self::assertSame('req-0001', $this->json($unauthenticated)['request_id']);

        $unknown = $this->call('GET', '/wikis/nope', self::ANA);
        $this->assertRefusal($unknown, 404, 'ACCESS_001');
        self::assertSame(['err' => 'Not found', 'ECODE' => 'ACCESS_001', 'request_id' => 'req-0001'], $this->json($unknown));

        $route = $this->call('GET', '/no/such/route', self::ANA);
        self::assertSame(404, $route->getStatusCode());
        self::assertSame('req-0001', $this->json($route)['request_id']);
    }

    public function testNoIdMeansNoField(): void
    {
        $unknown = $this->call('GET', '/wikis/nope', self::ANA);

        self::assertSame(['err' => 'Not found', 'ECODE' => 'ACCESS_001'], $this->json($unknown));
        self::assertStringNotContainsString('request_id', (string) $unknown->getContent());
    }

    public function testAFailingProviderNeverBreaksTheAnswer(): void
    {
        ApiCorrelationProvider::$currentId = 'req-0001';
        ApiCorrelationProvider::$failing   = true;

        $unknown = $this->call('GET', '/wikis/nope', self::ANA);

        self::assertSame(['err' => 'Not found', 'ECODE' => 'ACCESS_001'], $this->json($unknown));
    }

    public function testASuccessIsUnchanged(): void
    {
        ApiCorrelationProvider::$currentId = 'req-0001';

        self::assertArrayNotHasKey('request_id', $this->json($this->call('GET', '/wikis/eng', self::ANA)));
    }

    public function testTwoRequestsInOneKernelNeverShareAnId(): void
    {
        ApiCorrelationProvider::$currentId = 'req-aaaa';
        $first                             = $this->json($this->call('GET', '/wikis/nope', self::ANA));

        ApiCorrelationProvider::$currentId = 'req-bbbb';
        $second                            = $this->json($this->call('GET', '/wikis/nope', self::ANA));

        ApiCorrelationProvider::$currentId = null;
        $third                             = $this->json($this->call('GET', '/wikis/nope', self::ANA));

        self::assertSame('req-aaaa', $first['request_id']);
        self::assertSame('req-bbbb', $second['request_id']);
        self::assertArrayNotHasKey('request_id', $third, 'the id of the request before is not kept');
    }

    public function testAnInboundHeaderIsNeverEchoed(): void
    {
        $headers = ['X-Request-Id' => 'client-chosen', 'X-Correlation-Id' => 'client-chosen', 'Traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'];

        $without = $this->call('GET', '/wikis/nope', self::ANA, null, $headers);
        self::assertArrayNotHasKey('request_id', $this->json($without));
        self::assertStringNotContainsString('client-chosen', (string) $without->getContent());

        ApiCorrelationProvider::$currentId = 'req-host';
        $with                              = $this->call('GET', '/wikis/nope', self::ANA, null, $headers);
        self::assertSame('req-host', $this->json($with)['request_id']);
    }

    public function testAConflictAnswerCarriesTheIdAndAReplayCarriesTheRetrysOwn(): void
    {
        $page              = $this->page($this->eng, 'Runbook', 'one');
        $path              = '/wikis/eng/pages/' . $page->getId();
        $body              = ['content_markdown' => 'two', 'base_revision' => 1];
        ApiTestHost::$race = static function (): never {
            throw new ConcurrencyConflict(2, TransientFailureKind::Deadlock, null, new RuntimeException('SQL secret'), true);
        };

        ApiCorrelationProvider::$currentId = 'req-first';
        $first                             = $this->call('PUT', $path, self::ANA, $body, ['Idempotency-Key' => 'k-id']);
        $this->assertRefusal($first, 409, 'CONFLICT_002');
        self::assertSame('req-first', $this->json($first)['request_id']);

        ApiCorrelationProvider::$currentId = 'req-retry';
        $retry                             = $this->call('PUT', $path, self::ANA, $body, ['Idempotency-Key' => 'k-id']);
        self::assertSame('true', $retry->headers->get('Idempotency-Replayed'));
        self::assertSame('req-retry', $this->json($retry)['request_id'], 'the replay answers the retry');
        self::assertSame('CONFLICT_002', $this->json($retry)['ECODE']);

        ApiCorrelationProvider::$currentId = null;
        $quiet                             = $this->call('PUT', $path, self::ANA, $body, ['Idempotency-Key' => 'k-id']);
        self::assertSame('true', $quiet->headers->get('Idempotency-Replayed'));
        self::assertArrayNotHasKey('request_id', $this->json($quiet), 'the stored id is dropped when the retry has none');
    }

    public function testAnUncommittedConflictCarriesTheIdToo(): void
    {
        $page              = $this->page($this->eng, 'Runbook', 'one');
        ApiTestHost::$race = static function (): never {
            throw new ConcurrencyConflict(2, TransientFailureKind::Deadlock, null, new RuntimeException('SQL secret'), false);
        };

        ApiCorrelationProvider::$currentId = 'req-open';
        $response                          = $this->call('PUT', '/wikis/eng/pages/' . $page->getId(), self::ANA, ['content_markdown' => 'two', 'base_revision' => 1]);

        $this->assertRefusal($response, 409, 'CONFLICT_001');
        self::assertSame('req-open', $this->json($response)['request_id']);
    }
}
