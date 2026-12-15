<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\Event\WikiClientApiDeniedEvent;
use Nowo\WikiBundle\Event\WikiClientLoggedOutEvent;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * `POST logout` end to end (spec 281 FR-014): always 204 with a Bearer token, revokes only the presented token, needs
 * no scope, works for a person who lost the wiki, never an oracle.
 */
final class ClientApiLogoutTest extends ClientApiTestCase
{
    /** @var list<object> */
    private array $heard = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->heard = [];
        $dispatcher  = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        foreach ([WikiEvents::CLIENT_API_LOGGED_OUT, WikiEvents::CLIENT_API_DENIED] as $name) {
            $dispatcher->addListener($name, function (object $event): void {
                $this->heard[] = $event;
            });
        }
    }

    public function testLogoutRevokesThePresentedTokenOnly(): void
    {
        self::assertTrue($this->json($this->client('GET', '/me'))['features']['server_logout']);

        $response = $this->client('POST', '/logout', context: null);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getContent());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertCount(1, ApiClientHost::$revoked);
        self::assertStringStartsWith('wct-u-ana-', ApiClientHost::$revoked[0]);
        self::assertInstanceOf(WikiClientLoggedOutEvent::class, $this->heard[0]);
        self::assertTrue($this->heard[0]->revoked);
        self::assertSame('u-ana', $this->heard[0]->userId);
        self::assertSame('127.0.0.0/24', $this->heard[0]->network);

        // The token is dead; Bob's is not.
        $this->assertClientError($this->client('GET', '/wikis'), 401, 'invalid_token');
        self::assertSame(200, $this->client('GET', '/wikis', self::BOB_CLIENT)->getStatusCode());
    }

    public function testARetryAndAnUnknownTokenAreThe204WithoutAnOracle(): void
    {
        self::assertSame(204, $this->client('POST', '/logout')->getStatusCode());
        $this->heard = [];

        // Already revoked, unknown: the same answer, counted against the IP and reported.
        foreach ([self::ANA_CLIENT, 'never-issued'] as $secret) {
            $response = $this->client('POST', '/logout', $secret);
            self::assertSame(204, $response->getStatusCode());
            self::assertSame('', (string) $response->getContent());
        }
        self::assertCount(2, ApiTestHost::$failedIps);
        self::assertCount(2, $this->heard);
        self::assertInstanceOf(WikiClientApiDeniedEvent::class, $this->heard[0]);
        self::assertSame('logout_unknown_token', $this->heard[0]->reason);
        self::assertNull($this->heard[0]->tokenId);
    }

    public function testNoScopeModuleOrContextIsNeeded(): void
    {
        ApiClientHost::issue('no-scope', 'u-ana', []);
        ApiClientHost::issue('lost', 'u-bob', [WikiClientPrincipal::SCOPE_READ], moduleForbidden: true);

        self::assertSame(204, $this->client('POST', '/logout', 'no-scope', context: 'org:ghost')->getStatusCode());
        self::assertSame(204, $this->client('POST', '/logout', 'lost')->getStatusCode());
        self::assertCount(2, ApiClientHost::$revoked);
    }

    public function testWithoutABearerTokenIs401AndOnlyPostIsRouted(): void
    {
        $this->assertClientError($this->client('POST', '/logout', null), 401, 'invalid_token');
        $this->assertClientError($this->client('GET', '/logout'), 404, 'not_found');
        self::assertSame([], ApiClientHost::$revoked);
    }

    public function testBudgets(): void
    {
        // An IP over its failed-token budget: 429 before the resolver.
        ApiTestHost::$ipBlocked = true;
        $response               = $this->client('POST', '/logout');
        $this->assertClientError($response, 429, 'rate_limited');
        self::assertNotNull($response->headers->get('Retry-After'));
        ApiTestHost::$ipBlocked = false;

        // A token over its budget: 429, not revoked yet.
        ApiTestHost::$rateLimited = true;
        $this->assertClientError($this->client('POST', '/logout'), 429, 'rate_limited');
        self::assertSame([], ApiClientHost::$revoked);
    }

    public function testAFailingRevokerIs500AndTheTokenStaysValid(): void
    {
        ApiClientHost::$revokerFails = true;

        $this->assertClientError($this->client('POST', '/logout'), 500, 'server_error');

        ApiClientHost::$revokerFails = false;
        self::assertSame(200, $this->client('GET', '/wikis')->getStatusCode());
    }
}
