<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Entity\WikiComment;
use Nowo\WikiBundle\Entity\WikiCommentThread;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Tests\Api\App\ApiKernel;
use Nowo\WikiBundle\Tests\Api\App\ApiTestFiles;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;

use function array_column;

/**
 * Spec 281 rules of the client API: page-level threads only, no anchor on create, a plan without the wiki is the module
 * lost, ids are uuids, downloads are the bytes, file URLs keep the request's base path.
 */
final class ClientApiSpecRulesTest extends ClientApiTestCase
{
    public function testInlineThreadsDoNotExistHere(): void
    {
        $page              = $this->page($this->eng, 'Guide', 'x');
        [$inline, $quoted] = $this->inlineThread($page);
        $path              = '/wikis/eng/pages/' . $page->getId();
        $pageLevel         = $this->json($this->client('POST', $path . '/threads', body: ['body' => 'Page-level']));

        self::assertSame([$pageLevel['id']], array_column($this->json($this->client('GET', $path . '/threads'))['threads'], 'id'));
        $this->assertClientError($this->client('GET', $path . '/threads/' . $inline), 404, 'not_found');
        $this->assertClientError($this->client('POST', $path . '/threads/' . $inline . '/comments', body: ['body' => 'x']), 404, 'not_found');
        $this->assertClientError($this->client('PATCH', $path . '/comments/' . $quoted, body: ['body' => 'x']), 404, 'not_found');
        $this->assertClientError($this->client('DELETE', $path . '/comments/' . $quoted), 404, 'not_found');
    }

    public function testAnAnchorOrQuoteOnCreateIs403(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $path = '/wikis/eng/pages/' . $page->getId() . '/threads';

        foreach (['anchor' => ['v' => 1], 'quote' => 'some text'] as $field => $value) {
            $response = $this->client('POST', $path, body: ['body' => 'x', $field => $value]);
            $this->assertClientError($response, 403, 'anchor_not_supported');
            self::assertSame($field, $this->json($response)['field']);
        }
        self::assertSame([], $this->json($this->client('GET', $path))['threads']);
        // A null anchor is a page-level thread.
        self::assertSame(201, $this->client('POST', $path, body: ['body' => 'x', 'anchor' => null])->getStatusCode());
    }

    public function testAPlanWithoutTheWikiIsTheModuleLost(): void
    {
        ApiTestHost::$noPlan = ['eng'];

        $response = $this->client('GET', '/wikis/eng/pages');

        $this->assertClientError($response, 403, 'module_forbidden');
        self::assertSame('wiki', $this->json($response)['module']);
    }

    public function testThreadAndCommentIdsAreUuids(): void
    {
        $page = $this->page($this->eng, 'Guide', 'x');
        $path = '/wikis/eng/pages/' . $page->getId();

        $this->assertClientError($this->client('GET', $path . '/threads/not_a-uuid'), 404, 'not_found');
        $this->assertClientError($this->client('PATCH', $path . '/comments/ABC', body: ['body' => 'x']), 404, 'not_found');
    }

    public function testADownloadThatWouldRedirectFailsClosed(): void
    {
        if (ApiKernel::twinPorts()) {
            self::markTestSkipped('The framework-free file store answers a stream: it cannot redirect.');
        }
        ApiTestFiles::$wikis    = ['22222222-2222-4222-8222-000000000002' => 'eng'];
        ApiTestFiles::$stored   = ['22222222-2222-4222-8222-000000000002' => 'diagram.png'];
        ApiTestFiles::$redirect = true;

        $response = $this->client('GET', '/wikis/eng/files/22222222-2222-4222-8222-000000000002');

        $this->assertClientError($response, 500, 'server_error');
        self::assertNull($response->headers->get('Location'));
        self::assertStringNotContainsString('storage.example', (string) $response->getContent());
    }

    public function testFileUrlsKeepTheBasePath(): void
    {
        ApiTestFiles::$wikis = ['22222222-2222-4222-8222-000000000002' => 'eng'];
        $page                = $this->page($this->eng, 'Runbook', '![d](/files/22222222-2222-4222-8222-000000000002/preview)');

        $this->client->request('GET', '/app/index.php' . self::PREFIX . '/wikis/eng/pages/' . $page->getId(), [], [], [
            'HTTP_AUTHORIZATION'    => 'Bearer ' . self::ANA_CLIENT,
            'HTTP_X_BEACON_CONTEXT' => 'org:one',
            'HTTP_HOST'             => 'wiki.example',
            'HTTPS'                 => 'on',
            'SCRIPT_FILENAME'       => '/srv/app/index.php',
            'SCRIPT_NAME'           => '/app/index.php',
            'PHP_SELF'              => '/app/index.php',
        ]);

        $body = $this->json($this->client->getResponse());
        self::assertStringContainsString('https://wiki.example/app/index.php/api/wiki-client/v1/wikis/eng/files/22222222-2222-4222-8222-000000000002', (string) $body['content_markdown']);
    }

    /**
     * An inline thread with one comment, written as the web editor does.
     *
     * @return array{0: string, 1: string} the thread id and its comment's id
     */
    private function inlineThread(WikiPage $page): array
    {
        $em     = $this->wikiEm();
        $thread = new WikiCommentThread($em->find(WikiPage::class, $page->getId()) ?? $page, $em->find(TestUserEntity::class, 'u-ana'), '{"v":1}', 'quoted text');
        $one    = new WikiComment($thread, $em->find(TestUserEntity::class, 'u-ana'), 'Inline');
        $em->persist($thread);
        $em->persist($one);
        $em->flush();
        $em->clear();

        return [$thread->getId(), $one->getId()];
    }
}
