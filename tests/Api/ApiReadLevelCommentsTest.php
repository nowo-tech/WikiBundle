<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Event\WikiApiWriteEvent;
use Nowo\WikiBundle\Tests\Api\App\ApiAuditRecorder;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;

use function array_map;

/**
 * 2.8 (WK-API-READ-COMMENT, `api.read_level_comments: true`): a Read token starts threads and replies where its person
 * may comment. Resolving, editing or deleting a comment (even its own) and moderation keep their levels, and every
 * other check (reach, page, archived wiki, `ViewComments`, the person's `Comment`, audit) still runs.
 */
final class ApiReadLevelCommentsTest extends ApiTestCase
{
    protected static array $apiConfig = ['read_level_comments' => true];

    protected function setUp(): void
    {
        parent::setUp();
        // Bob may resolve on the web: a refusal below is the token's level, not the person.
        ApiTestHost::$grants['u-bob']['eng'] = [WikiAction::View, WikiAction::ViewComments, WikiAction::Comment, WikiAction::ResolveComment];
        $this->token('bob-read', 'u-bob', WikiApiLevel::Read);
    }

    public function testAReadTokenStartsThreadsAndReplies(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $path = '/wikis/eng/pages/' . $page->getId() . '/threads';

        $created = $this->call('POST', $path, 'bob-read', ['body' => 'Why?', 'anchor' => ['v' => 1]]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $thread = $this->json($created);
        self::assertSame('Why?', $thread['comments'][0]['body_markdown']);
        self::assertSame([['field' => 'anchor', 'reason' => 'not_supported']], $thread['warnings']);

        $replied = $this->call('POST', $path . '/' . $thread['id'] . '/comments', 'bob-read', ['body' => 'And how?']);
        self::assertSame(201, $replied->getStatusCode(), (string) $replied->getContent());
        self::assertCount(2, $this->json($replied)['comments']);
        self::assertSame(['thread.create', 'comment.create'], array_map(static fn (WikiApiWriteEvent $e): string => $e->operation, ApiAuditRecorder::$events));
        self::assertSame('tok-u-bob', ApiAuditRecorder::$events[0]->principal->tokenId);
    }

    public function testAReadTokenStillCannotResolveEditDeleteOrModerate(): void
    {
        $page                     = $this->page($this->eng, 'Guide', 'x');
        $path                     = '/wikis/eng/pages/' . $page->getId();
        $thread                   = $this->json($this->call('POST', $path . '/threads', 'bob-read', ['body' => 'Mine']));
        $mine                     = $thread['comments'][0]['id'];
        $hers                     = $this->json($this->call('POST', $path . '/threads/' . $thread['id'] . '/comments', self::ANA, ['body' => 'Hers']))['comments'][1]['id'];
        ApiAuditRecorder::$events = [];

        $this->assertRefusal($this->call('PATCH', $path . '/threads/' . $thread['id'], 'bob-read', ['resolved' => true]), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('PATCH', $path . '/comments/' . $mine, 'bob-read', ['body' => 'Edited']), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('PATCH', $path . '/comments/' . $hers, 'bob-read', ['body' => 'Edited']), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('DELETE', $path . '/comments/' . $mine, 'bob-read'), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('DELETE', $path . '/comments/' . $hers, 'bob-read'), 403, 'TOKEN_001');
        $this->assertRefusal($this->call('DELETE', $path . '/threads/' . $thread['id'], 'bob-read'), 403, 'TOKEN_001');
        self::assertSame([], ApiAuditRecorder::$events);
        self::assertFalse($this->json($this->call('GET', $path . '/threads/' . $thread['id'], 'bob-read'))['resolved']);
    }

    public function testEveryOtherCheckStillRuns(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $path = '/wikis/eng/pages/' . $page->getId() . '/threads';

        // Reach: a wiki or a page out of the token's where answers 404.
        $this->token('bob-ops', 'u-bob', WikiApiLevel::Read, WikiApiWhere::limitedTo([], ['ops']));
        $this->assertRefusal($this->call('POST', $path, 'bob-ops', ['body' => 'x']), 404, 'ACCESS_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/missing/threads', 'bob-read', ['body' => 'x']), 404, 'ACCESS_001');
        // The person: commenting needs Comment, and reading the comments ViewComments.
        ApiTestHost::$grants['u-bob']['eng'] = [WikiAction::View, WikiAction::ViewComments];
        $this->assertRefusal($this->call('POST', $path, 'bob-read', ['body' => 'x']), 403, 'ACCESS_002');
        ApiTestHost::$grants['u-bob']['eng'] = [WikiAction::View, WikiAction::Comment];
        $this->assertRefusal($this->call('POST', $path, 'bob-read', ['body' => 'x']), 403, 'ACCESS_002');
        // An archived wiki takes no comment.
        ApiTestHost::$grants['u-bob']['eng']   = [WikiAction::View, WikiAction::ViewComments, WikiAction::Comment];
        ApiTestHost::$wikis['eng']['archived'] = true;
        $this->assertRefusal($this->call('POST', $path, 'bob-read', ['body' => 'x']), 403, 'WIKI_002');
        self::assertSame([], ApiAuditRecorder::$events);
    }
}
