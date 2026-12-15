<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Event\WikiApiWriteEvent;
use Nowo\WikiBundle\Tests\Api\App\ApiAuditRecorder;
use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;

use function array_map;

/**
 * Client API comments end to end: the scope matrix, the per-comment rights, the author id and the audit channel.
 */
final class ClientApiCommentTest extends ClientApiTestCase
{
    private const BOB_COMMENTER = 'wct-secret-bob-comments';

    protected function setUp(): void
    {
        parent::setUp();
        ApiClientHost::issue(self::BOB_COMMENTER, 'u-bob', [WikiClientPrincipal::SCOPE_READ, WikiClientPrincipal::SCOPE_COMMENT]);
    }

    public function testAnaCommentsRepliesEditsAndDeletesHerOwn(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $path = '/wikis/eng/pages/' . $page->getId();

        $created = $this->client('POST', $path . '/threads', body: ['body' => 'Question?']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $thread  = $this->json($created);
        $comment = $thread['comments'][0];
        self::assertSame('Question?', $comment['body_markdown']);
        self::assertSame('api-u-ana', $comment['author']['id']);
        self::assertTrue($comment['can_edit']);
        self::assertTrue($comment['can_delete']);
        self::assertStringStartsWith('https://beacon.example/org:one/wiki/eng/' . $page->getId() . '#thread-' . $thread['id'], (string) $comment['web_url']);
        self::assertSame('https://beacon.example/org:one/wiki/eng/' . $page->getId() . '#thread-' . $thread['id'], $thread['web_url']);

        $replied = $this->client('POST', $path . '/threads/' . $thread['id'] . '/comments', body: ['body' => 'More.']);
        self::assertSame(201, $replied->getStatusCode(), (string) $replied->getContent());
        $second = $this->json($replied)['comments'][1]['id'];

        $edited = $this->client('PATCH', $path . '/comments/' . $second, body: ['body' => 'Edited.']);
        self::assertSame(200, $edited->getStatusCode(), (string) $edited->getContent());
        self::assertSame('Edited.', $this->json($edited)['comments'][1]['body_markdown']);

        self::assertSame(204, $this->client('DELETE', $path . '/comments/' . $second)->getStatusCode());
        self::assertCount(1, $this->json($this->client('GET', $path . '/threads/' . $thread['id']))['comments']);

        // Audited on the app channel with the client token.
        self::assertSame(['thread.create', 'comment.create', 'comment.edit', 'comment.delete'], array_map(static fn (WikiApiWriteEvent $e): string => $e->operation, ApiAuditRecorder::$events));
        self::assertSame('app', ApiAuditRecorder::$events[0]->principal->channel);
        self::assertStringStartsWith('wct-u-ana-', ApiAuditRecorder::$events[0]->principal->tokenId);
    }

    public function testScopeMatrix(): void
    {
        $page   = $this->page($this->eng, 'Guide', 'x');
        $path   = '/wikis/eng/pages/' . $page->getId();
        $thread = $this->json($this->client('POST', $path . '/threads', body: ['body' => 'Mine']));
        $id     = $thread['comments'][0]['id'];

        // wiki:read only: every read, no write (403 before the wiki is looked at), and no right on any comment.
        foreach ([
            ['POST', $path . '/threads', ['body' => 'x']],
            ['POST', $path . '/threads/' . $thread['id'] . '/comments', ['body' => 'x']],
            ['PATCH', $path . '/comments/' . $id, ['body' => 'x']],
            ['DELETE', $path . '/comments/' . $id, null],
            ['POST', '/wikis/ops/pages/' . $page->getId() . '/threads', ['body' => 'x']],
        ] as [$method, $url, $body]) {
            $response = $this->client($method, $url, self::BOB_CLIENT, $body);
            $this->assertClientError($response, 403, 'insufficient_scope');
            self::assertSame('Bearer error="insufficient_scope", scope="wiki:read wiki:comment"', $response->headers->get('WWW-Authenticate'));
        }
        $read = $this->json($this->client('GET', $path . '/threads/' . $thread['id'], self::BOB_CLIENT));
        self::assertFalse($read['comments'][0]['can_edit']);
        self::assertFalse($read['comments'][0]['can_delete']);

        // wiki:comment, but the person may not comment on this wiki: forbidden, and no right shown.
        $this->assertClientError($this->client('POST', $path . '/threads', self::BOB_COMMENTER, ['body' => 'x']), 403, 'forbidden');
        // Someone else's comment is never editable from the client, not even by a moderator.
        $this->assertClientError($this->client('PATCH', $path . '/comments/' . $id, self::BOB_COMMENTER, ['body' => 'x']), 403, 'forbidden');

        ApiTestHost::$grants['u-bob']['eng'][] = WikiAction::Comment;
        $bobs                                  = $this->json($this->client('POST', $path . '/threads/' . $thread['id'] . '/comments', self::BOB_COMMENTER, ['body' => 'Bob']));
        self::assertFalse($bobs['comments'][0]['can_edit']);
        self::assertTrue($bobs['comments'][1]['can_edit']);
        // Ana sees Bob's comment without rights, and the read token of Bob sees his own without rights either.
        $ana = $this->json($this->client('GET', $path . '/threads/' . $thread['id']));
        self::assertFalse($ana['comments'][1]['can_delete']);
        self::assertFalse($this->json($this->client('GET', $path . '/threads/' . $thread['id'], self::BOB_CLIENT))['comments'][1]['can_edit']);
    }

    public function testAuthorIdOnlyBesideARealNameOrForOnesOwn(): void
    {
        $page   = $this->page($this->eng, 'Guide', 'x');
        $path   = '/wikis/eng/pages/' . $page->getId();
        $thread = $this->json($this->client('POST', $path . '/threads', body: ['body' => 'Mine']));

        // Ana has no display name: Bob gets the label without her id; she gets her own.
        $seen = $this->json($this->client('GET', $path . '/threads/' . $thread['id'], self::BOB_CLIENT))['comments'][0]['author'];
        self::assertArrayHasKey('id', $seen);
        self::assertNull($seen['id']);
        self::assertSame('api-u-ana', $this->json($this->client('GET', $path . '/threads/' . $thread['id']))['comments'][0]['author']['id']);

    }

    public function testAWikiOutOfTheContextOrOutOfReachIs404(): void
    {
        $eng = $this->page($this->eng, 'Guide', 'x');
        $ops = $this->page($this->ops, 'Ops', 'x');

        // ops is in org:two only: from org:one it does not exist, even for a write.
        $this->assertClientError($this->client('POST', '/wikis/ops/pages/' . $ops->getId() . '/threads', body: ['body' => 'x']), 404, 'not_found');
        // A page of eng under ops' path does not exist.
        $this->assertClientError($this->client('POST', '/wikis/ops/pages/' . $eng->getId() . '/threads', body: ['body' => 'x'], context: 'org:two'), 404, 'not_found');
        // In org:two Ana sees ops but may not comment there.
        $this->assertClientError($this->client('POST', '/wikis/ops/pages/' . $ops->getId() . '/threads', body: ['body' => 'x'], context: 'org:two'), 403, 'forbidden');
        self::assertSame([], ApiAuditRecorder::$events);
    }

    public function testAThreadWhoseOnlyCommentWasDeleted(): void
    {
        $page   = $this->page($this->eng, 'Guide', 'x');
        $path   = '/wikis/eng/pages/' . $page->getId();
        $thread = $this->json($this->client('POST', $path . '/threads', body: ['body' => 'Mine']));

        self::assertSame(204, $this->client('DELETE', $path . '/comments/' . $thread['comments'][0]['id'])->getStatusCode());

        $after = $this->client('GET', $path . '/threads/' . $thread['id']);
        if ($after->getStatusCode() === 200) {
            foreach ($this->json($after)['comments'] as $comment) {
                self::assertTrue($comment['deleted']);
                self::assertFalse($comment['can_edit']);
            }
        } else {
            $this->assertClientError($after, 404, 'not_found');
        }
    }

    public function testRefusals(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $path = '/wikis/eng/pages/' . $page->getId();

        $this->assertClientError($this->client('POST', $path . '/threads', body: '{nope'), 400, 'invalid_json');
        $this->assertClientError($this->client('POST', $path . '/threads', body: []), 400, 'invalid_field');
        $this->assertClientError($this->client('POST', $path . '/threads', body: 'body=x', headers: ['Content-Type' => 'application/x-www-form-urlencoded']), 415, 'unsupported_media_type');
        $this->assertClientError($this->client('PATCH', $path . '/comments/11111111-1111-4111-8111-111111111111', body: ['body' => 'x']), 404, 'not_found');
        $this->assertClientError($this->client('POST', $path . '/threads/11111111-1111-4111-8111-111111111111/comments', body: ['body' => 'x']), 404, 'not_found');
    }
}
