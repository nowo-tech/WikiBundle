<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

/**
 * A person the wiki's role gate refuses (an inactive account for the wiki): `401 invalid_token`, the client signs out.
 */
final class ClientApiInactiveAccountTest extends ClientApiTestCase
{
    protected static array $wikiConfig = [
        'security'   => ['access_roles' => ['ROLE_WIKI']],
        'client_api' => ['principal_resolver' => 'app.client_host', 'context_policy' => 'app.client_host'],
    ];

    public function testAnInactiveAccountIs401(): void
    {
        $response = $this->client('GET', '/wikis');

        $this->assertClientError($response, 401, 'invalid_token');
        self::assertSame('Bearer error="invalid_token"', $response->headers->get('WWW-Authenticate'));
    }
}
