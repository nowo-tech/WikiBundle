<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;

/**
 * Client API reads end to end: wikis, pages, a page body in the viewer view, search, with `web_url` everywhere.
 */
final class ClientApiReadTest extends ClientApiTestCase
{
    public function testMeListsTheTokenAndItsContexts(): void
    {
        $response = $this->client('GET', '/me');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $body = $this->json($response);
        self::assertSame(1, $body['api_version']);
        self::assertSame(['id' => 'api-u-ana'], $body['user']);
        self::assertSame(['wiki:read', 'wiki:comment'], $body['scopes']);
        self::assertSame('org:one', $body['context']);
        self::assertSame([['key' => 'org:one', 'label' => 'Context org:one'], ['key' => 'org:two', 'label' => 'Context org:two']], $body['contexts']);
        self::assertSame(['comments' => true, 'comment_writes' => true, 'server_logout' => true], $body['features']);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame([], $response->headers->getCookies());
    }

    public function testWikisOfTheContextOnly(): void
    {
        $body = $this->json($this->client('GET', '/wikis'));

        self::assertCount(1, $body['wikis']);
        self::assertSame('eng', $body['wikis'][0]['slug']);
        self::assertSame('https://beacon.example/org:one/wiki/eng', $body['wikis'][0]['web_url']);

        $other = $this->json($this->client('GET', '/wikis', context: 'org:two'));
        self::assertSame(['ops'], array_column($other['wikis'], 'slug'));
    }

    public function testPageBodyIsTheViewerView(): void
    {
        $page = $this->page($this->eng, 'Guide', "# Guide\n\nHello **world**.");

        $response = $this->client('GET', '/wikis/eng/pages/' . $page->getId());

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $body = $this->json($response);
        self::assertSame('viewer', $body['content_view']);
        self::assertStringContainsString('Hello **world**', (string) $body['content_markdown']);
        self::assertSame('https://beacon.example/org:one/wiki/eng/' . $page->getId(), $body['web_url']);
    }

    public function testWithoutAWebUrlResolverTheFieldIsNull(): void
    {
        ApiClientHost::$webUrls = 'none';

        self::assertNull($this->json($this->client('GET', '/wikis/eng'))['web_url']);
    }
}
