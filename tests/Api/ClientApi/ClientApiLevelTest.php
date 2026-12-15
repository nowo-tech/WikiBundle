<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Api\Hook\WikiApiCommentLevelPolicyInterface;
use Nowo\WikiBundle\Api\Security\WikiApiGuard;
use Nowo\WikiBundle\Api\Value\WikiApiWiki;
use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Api\WikiApiPrincipal;
use Nowo\WikiBundle\Api\WikiApiRefusal;
use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\ClientApi\Model\WikiClientPrincipal;
use Nowo\WikiBundle\ClientApi\WikiClientCall;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Event\WikiApiWriteEvent;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Tests\Api\App\ApiAuditRecorder;
use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Spec 281 (owner decision): the client API's principal is always level `read`. It comments through the comment level
 * policy, never resolves, moderates or writes pages, never reads the source, and the host's policy for every other token
 * is unchanged (`api.read_level_comments` stays off here).
 */
final class ClientApiLevelTest extends ClientApiTestCase
{
    public function testCommentWritesRunAtReadOnTheAppChannel(): void
    {
        $page   = $this->page($this->eng, 'Guide', 'x');
        $path   = '/wikis/eng/pages/' . $page->getId();
        $thread = $this->json($this->client('POST', $path . '/threads', body: ['body' => 'Q']));
        $this->client('PATCH', $path . '/comments/' . $thread['comments'][0]['id'], body: ['body' => 'Q2']);
        $this->client('DELETE', $path . '/comments/' . $thread['comments'][0]['id']);

        self::assertCount(3, ApiAuditRecorder::$events);
        foreach (ApiAuditRecorder::$events as $event) {
            self::assertInstanceOf(WikiApiWriteEvent::class, $event);
            self::assertSame(WikiApiLevel::Read, $event->principal->level);
            self::assertSame('app', $event->principal->channel);
        }
    }

    public function testTheHostsPolicyIsUnchangedForOtherTokens(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $this->token('ana-read', 'u-ana', WikiApiLevel::Read);

        // The REST API's read token may not comment (api.read_level_comments is off) while the client may.
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $page->getId() . '/threads', 'ana-read', ['body' => 'x']), 403, 'TOKEN_001');
        self::assertSame(201, $this->client('POST', '/wikis/eng/pages/' . $page->getId() . '/threads', body: ['body' => 'x'])->getStatusCode());
    }

    public function testOnlyTheCallsOwnPrincipalGetsTheClientStep(): void
    {
        $policy   = self::getContainer()->get(WikiApiCommentLevelPolicyInterface::class);
        $requests = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(WikiApiCommentLevelPolicyInterface::class, $policy);
        self::assertInstanceOf(RequestStack::class, $requests);
        $ana   = WikiUserRefs::fromUser(new TestUserEntity('u-ana'));
        $where = WikiApiWhere::limitedTo(['owner-1'], []);
        $wiki  = new WikiApiWiki('eng', null, 'Engineering');
        $mine  = WikiApiPrincipal::of($ana, WikiApiLevel::Read, $where, 'wct-1', 'Desktop', WikiClientCall::CHANNEL);
        $twin  = WikiApiPrincipal::of($ana, WikiApiLevel::Read, $where, 'wct-1', 'Desktop', WikiClientCall::CHANNEL);

        $request = new Request();
        $request->attributes->set(WikiClientCall::ATTRIBUTE, new WikiClientCall(new WikiClientPrincipal($ana, [WikiClientPrincipal::SCOPE_READ, WikiClientPrincipal::SCOPE_COMMENT], 'wct-1'), $mine, 'org:one'));
        $requests->push($request);
        try {
            self::assertTrue($policy->allowsComment($mine, $wiki));
            // The same fields, another object (an in-process caller naming the channel `app`): the host's policy.
            self::assertFalse($policy->allowsComment($twin, $wiki));

            // Without wiki:comment, not even the call's own principal.
            $request->attributes->set(WikiClientCall::ATTRIBUTE, new WikiClientCall(new WikiClientPrincipal($ana, [WikiClientPrincipal::SCOPE_READ], 'wct-1'), $mine, 'org:one'));
            self::assertFalse($policy->allowsComment($mine, $wiki));
        } finally {
            $requests->pop();
        }
        // Outside a client request: the host's policy.
        self::assertFalse($policy->allowsComment($mine, $wiki));
    }

    public function testTheClientPrincipalNeverReachesPageWritesResolvingOrModeration(): void
    {
        $guard = self::getContainer()->get(WikiApiGuard::class);
        self::assertInstanceOf(WikiApiGuard::class, $guard);
        $space = $this->wikiEm()->find(WikiSpace::class, $this->eng->getId());
        self::assertInstanceOf(WikiSpace::class, $space);
        $principal = WikiApiPrincipal::of(WikiUserRefs::fromUser(new TestUserEntity('u-ana')), WikiApiLevel::Read, WikiApiWhere::limitedTo(['owner-1'], []), 'wct-1', 'Desktop', WikiClientCall::CHANNEL);

        // Ana holds every right on eng: only the level refuses.
        foreach ([WikiAction::ResolveComment, WikiAction::ModerateComments, WikiAction::Edit, WikiAction::Create, WikiAction::Archive, WikiAction::Delete, WikiAction::Comment] as $action) {
            try {
                $guard->require($principal, $action, $space);
                self::fail($action->name . ' reached');
            } catch (WikiApiRefusal $refusal) {
                self::assertSame('TOKEN_001', $refusal->ecode, $action->name);
            }
        }
    }

    public function testAnotherPersonsCommentIsNeverModeratedFromTheClient(): void
    {
        ApiTestHost::$grants['u-bob']['eng'][] = WikiAction::Comment;
        ApiClientHost::issue('bob-c', 'u-bob', [WikiClientPrincipal::SCOPE_READ, WikiClientPrincipal::SCOPE_COMMENT]);
        $page   = $this->page($this->eng, 'Guide', 'x');
        $path   = '/wikis/eng/pages/' . $page->getId();
        $thread = $this->json($this->client('POST', $path . '/threads', 'bob-c', ['body' => 'Bob']));

        // Ana may moderate comments in the web UI; from the client she may not delete Bob's.
        $this->assertClientError($this->client('DELETE', $path . '/comments/' . $thread['comments'][0]['id']), 403, 'forbidden');
        $this->assertClientError($this->client('PATCH', $path . '/comments/' . $thread['comments'][0]['id'], body: ['body' => 'x']), 403, 'forbidden');
    }

    public function testThePageBodyIsNeverTheSource(): void
    {
        $hidden                   = $this->page($this->eng, 'Hidden', 'x');
        ApiTestHost::$hiddenPages = ['hidden'];
        $page                     = $this->page($this->eng, 'Guide', 'See [[wiki:' . $hidden->getId() . ']].');

        $body = $this->json($this->client('GET', '/wikis/eng/pages/' . $page->getId()));

        self::assertSame('viewer', $body['content_view']);
        self::assertStringNotContainsString($hidden->getId(), (string) $body['content_markdown']);
    }
}
