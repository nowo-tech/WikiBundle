<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;

/**
 * Without `client_api.token_revoker` logout still answers 204, but nothing is revoked (`features.server_logout` false).
 */
final class ClientApiNoRevokerTest extends ClientApiTestCase
{
    protected static array $wikiConfig = ['client_api' => ['principal_resolver' => 'app.client_host', 'context_policy' => 'app.client_host']];

    public function testLogoutIs204WithoutRevoking(): void
    {
        self::assertFalse($this->json($this->client('GET', '/me'))['features']['server_logout']);

        self::assertSame(204, $this->client('POST', '/logout')->getStatusCode());

        self::assertSame([], ApiClientHost::$revoked);
        self::assertSame(200, $this->client('GET', '/wikis')->getStatusCode());
    }
}
