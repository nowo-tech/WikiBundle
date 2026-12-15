<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Tests\Api\App\ApiCommentLevelPolicy;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;

/**
 * 2.8 (WK-API-READ-COMMENT): `api.hooks.comment_level` decides the level of starting a thread and replying, here per
 * channel (Read comments through MCP, not REST) and per wiki. It replaces `api.read_level_comments` (on here) and is
 * never asked for resolving, editing, deleting or moderating.
 */
final class ApiCommentLevelHookTest extends ApiTestCase
{
    protected static array $apiConfig = ['read_level_comments' => true, 'hooks' => ['comment_level' => 'app.comment_level']];

    protected function setUp(): void
    {
        parent::setUp();
        ApiCommentLevelPolicy::reset();
        ApiTestHost::$grants['u-bob']['eng'] = [WikiAction::View, WikiAction::ViewComments, WikiAction::Comment, WikiAction::ResolveComment];
        $this->token('bob-read', 'u-bob', WikiApiLevel::Read);
        $this->token('bob', 'u-bob', WikiApiLevel::Edit);
        ApiTestHost::$tokens['bob-mcp'] = ['user' => 'u-bob', 'level' => WikiApiLevel::Read, 'where' => WikiApiWhere::everything(), 'channel' => 'mcp'];
    }

    public function testTheHostDecidesPerChannel(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $path = '/wikis/eng/pages/' . $page->getId() . '/threads';

        // REST Read: refused although the option is on (the hook replaces it).
        $this->assertRefusal($this->call('POST', $path, 'bob-read', ['body' => 'x']), 403, 'TOKEN_001');
        $created = $this->call('POST', $path, 'bob-mcp', ['body' => 'Through MCP']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $thread  = $this->json($created);
        $replied = $this->call('POST', $path . '/' . $thread['id'] . '/comments', 'bob-mcp', ['body' => 'Again']);
        self::assertSame(201, $replied->getStatusCode(), (string) $replied->getContent());
        $this->assertRefusal($this->call('POST', $path . '/' . $thread['id'] . '/comments', 'bob-read', ['body' => 'x']), 403, 'TOKEN_001');
        self::assertSame(['api:read:eng', 'mcp:read:eng', 'mcp:read:eng', 'api:read:eng'], ApiCommentLevelPolicy::$asked);

        // The levels of the other comment writes stay, and the hook is not asked for them.
        $mine = $thread['comments'][0]['id'];
        $this->assertRefusal($this->call('PATCH', $path . '/' . $thread['id'], 'bob-mcp', ['resolved' => true]), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('PATCH', '/wikis/eng/pages/' . $page->getId() . '/comments/' . $mine, 'bob-mcp', ['body' => 'y']), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('DELETE', '/wikis/eng/pages/' . $page->getId() . '/comments/' . $mine, 'bob-mcp'), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('DELETE', $path . '/' . $thread['id'], 'bob-mcp'), 403, 'TOKEN_001');
        self::assertCount(4, ApiCommentLevelPolicy::$asked);

        // The person still decides after the hook.
        ApiTestHost::$grants['u-bob']['eng'] = [WikiAction::View, WikiAction::ViewComments];
        $this->assertRefusal($this->call('POST', $path, 'bob-mcp', ['body' => 'x']), 403, 'ACCESS_002');
    }

    public function testTheHostMayCloseAWikiToEveryLevel(): void
    {
        $page                          = $this->page($this->eng, 'Guide', 'x');
        $path                          = '/wikis/eng/pages/' . $page->getId();
        $thread                        = $this->json($this->call('POST', $path . '/threads', 'bob', ['body' => 'Mine']));
        ApiCommentLevelPolicy::$closed = ['eng'];

        $this->assertRefusal($this->call('POST', $path . '/threads', 'bob', ['body' => 'x']), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('POST', $path . '/threads/' . $thread['id'] . '/comments', self::ANA, ['body' => 'x']), 403, 'TOKEN_001');
        // Editing one's own comment does not ask it.
        $edited = $this->call('PATCH', $path . '/comments/' . $thread['comments'][0]['id'], 'bob', ['body' => 'Edited']);
        self::assertSame(200, $edited->getStatusCode(), (string) $edited->getContent());
    }
}
