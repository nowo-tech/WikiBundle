<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;

/**
 * A host that forgot the client API's firewall: every route fails closed (500), logout included, and the resolver is
 * never asked.
 */
final class ClientApiNoFirewallTest extends ClientApiTestCase
{
    protected static bool $withFirewall = false;

    public function testEveryRouteFailsClosed(): void
    {
        foreach ([['GET', '/wikis'], ['POST', '/logout']] as [$method, $path]) {
            $response = $this->client($method, $path);
            self::assertSame(500, $response->getStatusCode());
            self::assertSame('server_error', $this->json($response)['error']);
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
        self::assertSame([], ApiClientHost::$seen);
        self::assertSame([], ApiClientHost::$revoked);
    }
}
