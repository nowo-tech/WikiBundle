<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

/**
 * Comments off (`comments.enabled: false`): `me` says so and the thread routes do not exist.
 */
final class ClientApiCommentsOffTest extends ClientApiTestCase
{
    protected static array $wikiConfig = [
        'comments'   => ['enabled' => false],
        'client_api' => ['principal_resolver' => 'app.client_host', 'context_policy' => 'app.client_host'],
    ];

    public function testNoComments(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');

        self::assertSame(['comments' => false, 'comment_writes' => false, 'server_logout' => false], $this->json($this->client('GET', '/me'))['features']);
        $this->assertClientError($this->client('GET', '/wikis/eng/pages/' . $page->getId() . '/threads'), 404, 'not_found');
        $this->assertClientError($this->client('POST', '/wikis/eng/pages/' . $page->getId() . '/threads', body: ['body' => 'x']), 404, 'not_found');
    }
}
