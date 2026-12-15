<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\Tests\Api\ApiTestCase;
use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;
use Symfony\Component\HttpFoundation\Response;

use function is_array;
use function json_encode;
use function str_replace;
use function strtoupper;

use const JSON_THROW_ON_ERROR;

/**
 * The client API's end-to-end tests (2.10.0): the API test host with `client_api` on, its own stateless firewall and
 * real family tokens resolved by {@see ApiClientHost}. Ana reads and comments (`wiki:read wiki:comment`) in context
 * `org:one` (owner-1: the `eng` wiki) and `org:two` (owner-2: `ops`); Bob reads only (`wiki:read`) in `org:one`.
 */
abstract class ClientApiTestCase extends ApiTestCase
{
    protected const PREFIX = '/api/wiki-client/v1';

    protected const ANA_CLIENT = 'wct-secret-ana';

    protected const BOB_CLIENT = 'wct-secret-bob';

    protected static array $wikiConfig = ['client_api' => [
        'principal_resolver' => 'app.client_host',
        'context_policy'     => 'app.client_host',
        'web_url_resolver'   => 'app.client_host',
        'token_revoker'      => 'app.client_host',
    ]];

    protected function setUp(): void
    {
        ApiClientHost::reset();
        parent::setUp();
        ApiClientHost::$contexts = [
            'u-ana' => ['org:one' => WikiApiWhere::limitedTo(['owner-1'], []), 'org:two' => WikiApiWhere::limitedTo(['owner-2'], [])],
            'u-bob' => ['org:one' => WikiApiWhere::limitedTo(['owner-1'], [])],
        ];
        ApiClientHost::issue(self::ANA_CLIENT, 'u-ana', [WikiClientPrincipal::SCOPE_READ, WikiClientPrincipal::SCOPE_COMMENT]);
        ApiClientHost::issue(self::BOB_CLIENT, 'u-bob', [WikiClientPrincipal::SCOPE_READ]);
    }

    /**
     * @param array<string, mixed>|string|null $body
     * @param array<string, string> $headers
     */
    protected function client(string $method, string $path, ?string $secret = self::ANA_CLIENT, array|string|null $body = null, array $headers = [], ?string $context = 'org:one'): Response
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_HOST' => 'wiki.example', 'HTTPS' => 'on'];
        if ($secret !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $secret;
        }
        if ($context !== null) {
            $server['HTTP_X_BEACON_CONTEXT'] = $context;
        }
        foreach ($headers as $name => $value) {
            $key                                                     = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_' . $key] = $value;
        }
        $content = is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body;
        if ($content !== null && !isset($server['CONTENT_TYPE'])) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $this->client->request($method, self::PREFIX . $path, [], [], $server, $content);
        $this->em()->clear();

        return $this->client->getResponse();
    }

    protected function assertClientError(Response $response, int $status, string $error): void
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $body = $this->json($response);
        self::assertFalse($body['ok'] ?? null, (string) $response->getContent());
        self::assertSame($error, $body['error'] ?? null, (string) $response->getContent());
        self::assertArrayHasKey('request_id', $body);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }
}
