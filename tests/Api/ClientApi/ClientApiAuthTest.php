<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\Event\WikiClientApiDeniedEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;
use Nowo\WikiBundle\Tests\Api\App\ApiCorrelationProvider;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function array_map;
use function str_repeat;

/**
 * Client API authentication end to end: the token, the account, the module, the budget and the context, each with its
 * answer and its refusal event.
 */
final class ClientApiAuthTest extends ClientApiTestCase
{
    /** @var list<WikiClientApiDeniedEvent> */
    private array $denied = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->denied = [];
        $dispatcher   = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(WikiEvents::CLIENT_API_DENIED, function (WikiClientApiDeniedEvent $event): void {
            $this->denied[] = $event;
        });
    }

    public function testNoTokenUnknownTokenAndAnotherFamilyAre401(): void
    {
        foreach ([null, 'nope', 'Basic abc', str_repeat('a', 4097)] as $secret) {
            $response = $this->client('GET', '/wikis', $secret === 'Basic abc' ? null : $secret, headers: $secret === 'Basic abc' ? ['Authorization' => 'Basic abc'] : []);
            $this->assertClientError($response, 401, 'invalid_token');
            self::assertSame('Bearer error="invalid_token"', $response->headers->get('WWW-Authenticate'));
        }
        ApiClientHost::issue('tasks-token', 'u-ana', [WikiClientPrincipal::SCOPE_READ], family: 'tasks');
        $this->assertClientError($this->client('GET', '/wikis', 'tasks-token'), 401, 'invalid_token');

        // Every presented credential that fails counts for the IP; a request without one does not.
        self::assertCount(4, ApiTestHost::$failedIps);
        self::assertSame(['invalid_token'], array_values(array_unique(array_map(static fn (WikiClientApiDeniedEvent $e): string => $e->reason, $this->denied))));
        self::assertSame('127.0.0.0/24', $this->denied[0]->network);
        self::assertNull($this->denied[0]->tokenId);
        // The resolver never saw the token, only the request's path, method and context header.
        self::assertSame('/api/wiki-client/v1/wikis', ApiClientHost::$seen[0]->path);
        self::assertSame('org:one', ApiClientHost::$seen[0]->contextHeader);
    }

    public function testARevokedTokenIs401OnTheNextRequest(): void
    {
        self::assertSame(200, $this->client('GET', '/wikis')->getStatusCode());
        ApiClientHost::$revoked[] = $this->json($this->client('GET', '/me'))['user']['id'] === 'api-u-ana' ? $this->tokenId() : '';

        $this->assertClientError($this->client('GET', '/wikis'), 401, 'invalid_token');
    }

    public function testAnIpOverItsFailedTokenBudgetIs429BeforeTheResolver(): void
    {
        ApiTestHost::$ipBlocked = true;

        $response = $this->client('GET', '/wikis');

        $this->assertClientError($response, 429, 'rate_limited');
        self::assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'));
        self::assertSame([], ApiClientHost::$seen);
        self::assertSame('rate_limited', $this->denied[0]->reason);
    }

    public function testATokenOverItsBudgetIs429WithRetryAfter(): void
    {
        ApiTestHost::$rateLimited = true;

        $response = $this->client('GET', '/wikis');

        $this->assertClientError($response, 429, 'rate_limited');
        self::assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'));
        self::assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
        self::assertSame('rate_limited', $this->denied[0]->reason);
        self::assertSame($this->tokenId(), $this->denied[0]->tokenId);
        self::assertSame('u-ana', $this->denied[0]->userId);

        // The budget is spent before the scope and context refusals too.
        $this->assertClientError($this->client('GET', '/wikis', context: 'org:nope'), 429, 'rate_limited');
    }

    public function testALostWikiModuleIs403ModuleForbidden(): void
    {
        ApiClientHost::issue('lost', 'u-ana', [WikiClientPrincipal::SCOPE_READ], moduleForbidden: true);

        $response = $this->client('GET', '/wikis', 'lost');

        $this->assertClientError($response, 403, 'module_forbidden');
        self::assertSame('wiki', $this->json($response)['module']);
        self::assertNull($response->headers->get('WWW-Authenticate'));
        self::assertSame('module_forbidden', $this->denied[0]->reason);
    }

    public function testATokenWithoutTheReadScopeIs403(): void
    {
        ApiClientHost::issue('comment-only', 'u-ana', [WikiClientPrincipal::SCOPE_COMMENT, 'wiki:write']);

        $response = $this->client('GET', '/wikis', 'comment-only');

        $this->assertClientError($response, 403, 'insufficient_scope');
        self::assertSame('Bearer error="insufficient_scope", scope="wiki:read"', $response->headers->get('WWW-Authenticate'));
    }

    public function testContexts(): void
    {
        $this->assertClientError($this->client('GET', '/wikis', context: null), 400, 'context_required');
        $this->assertClientError($this->client('GET', '/wikis', context: 'org one'), 400, 'invalid_context');
        $this->assertClientError($this->client('GET', '/wikis', context: 'org:' . str_repeat('a', 130)), 400, 'invalid_context');
        // Bob is not a member of org:two: the same answer as a context that does not exist.
        $this->assertClientError($this->client('GET', '/wikis', self::BOB_CLIENT, context: 'org:two'), 403, 'context_forbidden');
        $this->assertClientError($this->client('GET', '/wikis', context: 'org:ghost'), 403, 'context_forbidden');

        // A token bound to a context runs in it without the header, and never opens another one.
        ApiClientHost::issue('bound', 'u-ana', [WikiClientPrincipal::SCOPE_READ], 'org:two');
        self::assertSame(['ops'], array_column($this->json($this->client('GET', '/wikis', 'bound', context: null))['wikis'], 'slug'));
        self::assertSame(200, $this->client('GET', '/wikis', 'bound', context: 'org:two')->getStatusCode());
        $this->assertClientError($this->client('GET', '/wikis', 'bound', context: 'org:one'), 403, 'context_forbidden');

        // Membership is checked on every request.
        unset(ApiClientHost::$contexts['u-ana']['org:two']);
        $this->assertClientError($this->client('GET', '/wikis', 'bound', context: null), 403, 'context_forbidden');
    }

    public function testAContextOfEverythingIsAHostErrorAndFailsClosed(): void
    {
        ApiClientHost::$contexts['u-ana']['org:one'] = WikiApiWhere::everything();

        $this->assertClientError($this->client('GET', '/wikis'), 500, 'server_error');
        self::assertSame('context_everything', $this->denied[0]->reason);
    }

    public function testAnUnknownPathAndAWrongMethodAnswer404InTheClientShape(): void
    {
        $this->assertClientError($this->client('GET', '/nothing-here'), 404, 'not_found');
        $this->assertClientError($this->client('PUT', '/wikis/eng'), 404, 'not_found');
        $this->assertClientError($this->client('GET', '/wikis/eng/pages/not-a-uuid'), 404, 'not_found');
    }

    public function testErrorsCarryTheRequestId(): void
    {
        ApiCorrelationProvider::$currentId = 'req-123';

        self::assertSame('req-123', $this->json($this->client('GET', '/wikis', 'nope'))['request_id']);
        self::assertSame('req-123', $this->json($this->client('GET', '/wikis/ops'))['request_id']);
        self::assertArrayNotHasKey('request_id', $this->json($this->client('GET', '/wikis')));
    }

    public function testTheRestApiTokenIsNotAClientToken(): void
    {
        // The REST API's token (`ANA`) is unknown to the client family, and a client token is unknown to the REST API.
        $this->assertClientError($this->client('GET', '/wikis', self::ANA), 401, 'invalid_token');
        $this->assertRefusal($this->call('GET', '/wikis', self::ANA_CLIENT), 401, 'OAUTH_019');
    }

    private function tokenId(): string
    {
        foreach (ApiClientHost::$tokens as $hash => $token) {
            if ($token['user'] === 'u-ana' && $token['scopes'] === [WikiClientPrincipal::SCOPE_READ, WikiClientPrincipal::SCOPE_COMMENT]) {
                return 'wct-u-ana-' . $hash[0] . $hash[1] . $hash[2] . $hash[3];
            }
        }

        return '';
    }
}
