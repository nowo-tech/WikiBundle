<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

use function array_filter;
use function in_array;

/**
 * 2.14.1: the client API and the wiki API recognise their requests as the router does (the matched route, else the path
 * decoded once), so another spelling of a path gets the API's own answer and headers.
 */
final class ClientApiEncodedPathTest extends ClientApiTestCase
{
    private const FRONT_CONTROLLER = ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/app/public/index.php'];

    /**
     * @return iterable<string, array{0: string, 1?: array<string, string>}>
     */
    public static function clientPaths(): iterable
    {
        yield 'plain' => ['/api/wiki-client/v1/'];
        yield 'encoded letter of the prefix' => ['/api/w%69ki-client/v1/'];
        yield 'upper-case hexadecimal digits' => ['/api/wiki%2Dclient/v1/'];
        yield 'encoded slash' => ['/api%2Fwiki-client/v1%2f'];
        yield 'front controller' => ['/index.php/api/w%69ki-client/v1/', self::FRONT_CONTROLLER];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('clientPaths')]
    public function testEverySpellingTheRouterMatchesGetsTheClientApisAnswer(string $prefix, array $server = []): void
    {
        foreach (['wikis', 'w%69kis'] as $path) {
            $this->assertClientError($this->request('GET', $prefix . $path, null, $server), 401, 'invalid_token');
        }
        self::assertSame([], ApiClientHost::$seen);
        self::assertSame([], ApiTestHost::$failedIps);

        $this->assertClientError($this->request('GET', $prefix . 'wikis', 'never-issued', $server), 401, 'invalid_token');
        self::assertCount(1, ApiClientHost::$seen, 'one resolver call');
        self::assertCount(1, ApiTestHost::$failedIps, 'one failed token for the address');

        self::assertSame(200, $this->request('GET', $prefix . 'wikis', self::ANA_CLIENT, $server)->getStatusCode());
        self::assertCount(1, ApiTestHost::$failedIps);

        // An address over its failed-token budget is refused before the resolver is asked.
        ApiTestHost::$ipBlocked = true;
        $this->assertClientError($this->request('GET', $prefix . 'wikis', self::ANA_CLIENT, $server), 429, 'rate_limited');
        self::assertCount(2, ApiClientHost::$seen);
        $this->assertNoErrorLogged();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownClientPaths(): iterable
    {
        yield 'encoded prefix' => ['/api/w%69ki-client/v1/nothing'];
        yield 'other letter case after the prefix' => ['/api/w%69ki-client/v1/WIKIS'];
        yield 'encoded twice after the prefix' => ['/api/wiki-client/v1/w%2569kis'];
    }

    #[DataProvider('unknownClientPaths')]
    public function testAnUnknownPathUnderTheEncodedPrefixIsTheClientApis404(string $path): void
    {
        foreach ([null, self::ANA_CLIENT] as $token) {
            $this->assertClientError($this->request('GET', $path, $token), 404, 'not_found');
        }
        $this->assertNoErrorLogged();
    }

    public function testATrailingSlashIsAuthenticatedAndRedirected(): void
    {
        foreach (['/api/wiki-client/v1/wikis/', '/api/w%69ki-client/v1/wikis/'] as $path) {
            $this->assertClientError($this->request('GET', $path, null), 401, 'invalid_token');
            self::assertSame(301, $this->request('GET', $path, self::ANA_CLIENT)->getStatusCode());
        }
        $this->assertNoErrorLogged();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignPaths(): iterable
    {
        yield 'client API, encoded twice' => ['/api/w%2569ki-client/v1/wikis'];
        yield 'client API, other letter case' => ['/API/wiki-client/v1/wikis'];
        yield 'client API, other letter case, encoded' => ['/api/%57iki-client/v1/wikis'];
        yield 'wiki API, encoded twice' => ['/api/w%2569ki/v1/wikis'];
        yield 'wiki API, other letter case' => ['/api/%57iki/v1/wikis'];
    }

    #[DataProvider('foreignPaths')]
    public function testAPathTheRouterDoesNotMatchIsNotTheApis(string $path): void
    {
        $this->client->request('GET', $path, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . self::ANA_CLIENT]);

        $response = $this->client->getResponse();
        self::assertSame(404, $response->getStatusCode());
        self::assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'), 'the host\'s own 404');
        self::assertSame([], ApiClientHost::$seen);
    }

    /**
     * @return iterable<string, array{0: string, 1?: array<string, string>}>
     */
    public static function wikiApiPaths(): iterable
    {
        yield 'plain' => ['/api/wiki/v1/'];
        yield 'encoded letter of the prefix' => ['/api/w%69ki/v1/'];
        yield 'encoded slash' => ['/api%2Fwiki/v1%2f'];
        yield 'front controller' => ['/index.php/api/w%69ki/v1/', self::FRONT_CONTROLLER];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('wikiApiPaths')]
    public function testTheWikiApiAnswersEverySpellingToo(string $prefix, array $server = []): void
    {
        $this->assertRefusal($this->request('GET', $prefix . 'wikis', null, $server), 401, 'OAUTH_017');
        $this->assertRefusal($this->request('GET', $prefix . 'wikis', 'never-issued', $server), 401, 'OAUTH_019');
        self::assertCount(1, ApiTestHost::$failedIps, 'one failed token for the address');
        self::assertSame(200, $this->request('GET', $prefix . 'wikis', self::ANA, $server)->getStatusCode());
        foreach (['nothing', 'WIKIS', 'w%2569kis'] as $path) {
            foreach ([null, self::ANA] as $token) {
                $this->assertRefusal($this->request('GET', $prefix . $path, $token, $server), 404, 'ACCESS_001');
            }
        }
        self::assertSame(301, $this->request('GET', $prefix . 'wikis/', self::ANA, $server)->getStatusCode());
        $this->assertNoErrorLogged();
    }

    /**
     * An API request by its whole path; every answer carries the API's headers.
     *
     * @param array<string, string> $server
     */
    private function request(string $method, string $path, ?string $token, array $server = []): Response
    {
        $server += ['HTTP_X_BEACON_CONTEXT' => 'org:one'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }
        $this->client->request($method, $path, [], [], $server);
        $this->em()->clear();
        $response = $this->client->getResponse();
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        return $response;
    }

    private function assertNoErrorLogged(): void
    {
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);
        self::assertSame([], array_filter($logger->records, static fn (array $record): bool => in_array($record['level'], ['error', 'critical', 'alert', 'emergency'], true)));
    }
}
