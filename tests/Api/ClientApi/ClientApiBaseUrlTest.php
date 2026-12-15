<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Tests\Api\App\ApiTestFiles;

/**
 * `client_api.base_url`: file links are built from it, never from the request's host.
 */
final class ClientApiBaseUrlTest extends ClientApiTestCase
{
    protected static array $wikiConfig = ['client_api' => [
        'principal_resolver' => 'app.client_host',
        'context_policy'     => 'app.client_host',
        'base_url'           => 'https://files.example/app',
    ]];

    public function testFileLinksUseTheConfiguredBaseUrl(): void
    {
        ApiTestFiles::$wikis = ['22222222-2222-4222-8222-000000000002' => 'eng'];
        $page                = $this->page($this->eng, 'Runbook', '![d](/files/22222222-2222-4222-8222-000000000002/preview)');

        $body = (string) $this->json($this->client('GET', '/wikis/eng/pages/' . $page->getId(), headers: ['Host' => 'evil.example']))['content_markdown'];

        self::assertStringContainsString('https://files.example/app/api/wiki-client/v1/wikis/eng/files/22222222-2222-4222-8222-000000000002', $body);
        self::assertStringNotContainsString('evil.example', $body);
    }
}
