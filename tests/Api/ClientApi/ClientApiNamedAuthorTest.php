<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;

/**
 * With `history.show_names`, a comment author shown under a real name carries their public id.
 */
final class ClientApiNamedAuthorTest extends ClientApiTestCase
{
    protected static array $wikiConfig = [
        'history'    => ['show_names' => true],
        'client_api' => ['principal_resolver' => 'app.client_host', 'context_policy' => 'app.client_host'],
    ];

    protected function tearDown(): void
    {
        TestUserEntity::$names = [];
        parent::tearDown();
    }

    public function testTheIdIsGivenBesideARealName(): void
    {
        TestUserEntity::$names                 = ['u-ana' => 'Maria Pérez'];
        ApiTestHost::$grants['u-bob']['eng'][] = WikiAction::Comment;
        $page                                  = $this->page($this->eng, 'Guide', 'x');
        $path                                  = '/wikis/eng/pages/' . $page->getId();
        $thread                                = $this->json($this->client('POST', $path . '/threads', body: ['body' => 'Mine']));

        $author = $this->json($this->client('GET', $path . '/threads/' . $thread['id'], self::BOB_CLIENT))['comments'][0]['author'];

        self::assertSame('Maria Pérez', $author['name']);
        self::assertSame('api-u-ana', $author['id']);
        TestUserEntity::$names = [];
        // No web URL resolver: every web_url is null.
        self::assertNull($thread['web_url']);
        self::assertNull($thread['comments'][0]['web_url']);
    }
}
