<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api\ClientApi;

use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Tests\Api\App\ApiClientHost;
use Nowo\WikiBundle\Tests\Api\App\ApiTestFiles;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;

use function array_column;
use function substr_count;

/**
 * Client API isolation end to end: a context (tenant) never reaches another's wikis, pages, threads, search hits or
 * files, and a token never reaches what its person cannot.
 */
final class ClientApiIsolationTest extends ClientApiTestCase
{
    private const ENG_FILE = '22222222-2222-4222-8222-000000000002';

    private const OPS_FILE = '22222222-2222-4222-8222-000000000001';

    public function testAnotherContextsWikiDoesNotExist(): void
    {
        $ops = $this->page($this->ops, 'Ops runbook', 'x');

        foreach (['/wikis/ops', '/wikis/ops/pages', '/wikis/ops/pages/' . $ops->getId(), '/wikis/ops/pages/' . $ops->getId() . '/threads', '/wikis/ops/files/' . self::OPS_FILE] as $path) {
            $this->assertClientError($this->client('GET', $path), 404, 'not_found');
            self::assertSame(200, $this->client('GET', $path === '/wikis/ops/files/' . self::OPS_FILE ? '/wikis/ops' : $path, context: 'org:two')->getStatusCode(), $path);
        }
        // A page of ops under eng's path does not exist either.
        $this->assertClientError($this->client('GET', '/wikis/eng/pages/' . $ops->getId()), 404, 'not_found');
        // A person the wiki does not let in: Bob has no grant on ops, even in a context listing it.
        ApiTestHost::$grants['u-bob']                = ['eng' => [WikiAction::View]];
        ApiClientHost::$contexts['u-bob']['org:two'] = WikiApiWhere::limitedTo(['owner-2'], []);
        $this->assertClientError($this->client('GET', '/wikis/ops/pages/' . $ops->getId(), self::BOB_CLIENT, context: 'org:two'), 404, 'not_found');
        self::assertSame([], $this->json($this->client('GET', '/wikis', self::BOB_CLIENT, context: 'org:two'))['wikis']);
    }

    public function testSearchStaysInTheContext(): void
    {
        $this->page($this->eng, 'Backup policy', 'Weekly backups.');
        $this->page($this->ops, 'Ops backup', 'x');

        $one = $this->json($this->client('GET', '/search?q=backup'));
        self::assertSame(['Backup policy'], array_column(array_column($one['hits'], 'page'), 'title'));
        self::assertStringStartsWith('https://beacon.example/org:one/wiki/eng/', (string) $one['hits'][0]['web_url']);
        self::assertSame(['Ops backup'], array_column(array_column($this->json($this->client('GET', '/search?q=backup', context: 'org:two'))['hits'], 'page'), 'title'));
        $this->assertClientError($this->client('GET', '/search?q=backup&wiki=ops'), 404, 'not_found');
        $this->assertClientError($this->client('GET', '/search'), 400, 'invalid_field');
    }

    public function testEmbeddedFilesPointToTheClientApiAndOthersAreNeutralised(): void
    {
        ApiTestFiles::$wikis  = [self::OPS_FILE => 'ops', self::ENG_FILE => 'eng'];
        ApiTestFiles::$stored = [self::OPS_FILE => 'salaries.pdf', self::ENG_FILE => 'diagram.png'];
        $page                 = $this->page($this->eng, 'Runbook', '![eng diagram](/files/' . self::ENG_FILE . "/preview)\n\nSee [salaries 2026.pdf](/files/" . self::OPS_FILE . '/original).');

        $body = (string) $this->json($this->client('GET', '/wikis/eng/pages/' . $page->getId()))['content_markdown'];

        self::assertStringContainsString('![eng diagram](https://wiki.example/api/wiki-client/v1/wikis/eng/files/' . self::ENG_FILE . ')', $body);
        self::assertStringNotContainsString(self::OPS_FILE, $body);
        self::assertStringNotContainsString('salaries', $body);
        self::assertSame(1, substr_count($body, 'Content not visible'));

        // Comments get the same rewrite.
        $thread  = $this->json($this->client('POST', '/wikis/eng/pages/' . $page->getId() . '/threads', body: ['body' => '![d](/files/' . self::ENG_FILE . '/preview) [s](/files/' . self::OPS_FILE . '/original)']));
        $comment = (string) $thread['comments'][0]['body_markdown'];
        self::assertStringContainsString('https://wiki.example/api/wiki-client/v1/wikis/eng/files/' . self::ENG_FILE, $comment);
        self::assertStringNotContainsString(self::OPS_FILE, $comment);
    }

    public function testTheDownloadServesOnlyFilesInReach(): void
    {
        ApiTestFiles::$wikis  = [self::OPS_FILE => 'ops', self::ENG_FILE => 'eng'];
        ApiTestFiles::$stored = [self::OPS_FILE => 'salaries.pdf', self::ENG_FILE => 'diagram.png'];

        $download = $this->client('GET', '/wikis/eng/files/' . self::ENG_FILE);
        self::assertSame(200, $download->getStatusCode());
        // The framework-free twin names the file; both are attachments.
        self::assertStringStartsWith('attachment', (string) $download->headers->get('Content-Disposition'));
        self::assertNotNull($download->headers->get('Content-Security-Policy'));
        self::assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
        self::assertSame('no-store, private', $download->headers->get('Cache-Control'));

        // Another wiki's file under this wiki, a wiki of another context, an unknown file, a file id that is not one.
        $this->assertClientError($this->client('GET', '/wikis/eng/files/' . self::OPS_FILE), 404, 'not_found');
        $this->assertClientError($this->client('GET', '/wikis/ops/files/' . self::OPS_FILE), 404, 'not_found');
        $this->assertClientError($this->client('GET', '/wikis/eng/files/33333333-3333-4333-8333-333333333333'), 404, 'not_found');
        $this->assertClientError($this->client('GET', '/wikis/eng/files/..%2F..%2Fetc'), 404, 'not_found');
        self::assertSame(200, $this->client('GET', '/wikis/ops/files/' . self::OPS_FILE, context: 'org:two')->getStatusCode());
    }

    public function testPagesListAndPaging(): void
    {
        $root = $this->page($this->eng, 'Root', 'x');
        $this->page($this->eng, 'Child', 'x', $root);

        $list = $this->json($this->client('GET', '/wikis/eng/pages'));
        self::assertCount(2, $list['pages']);
        foreach ($list['pages'] as $item) {
            self::assertStringStartsWith('https://beacon.example/org:one/wiki/eng/', (string) $item['web_url']);
        }
        self::assertSame(['Child'], array_column($this->json($this->client('GET', '/wikis/eng/pages?parent=' . $root->getId()))['pages'], 'title'));
        $this->assertClientError($this->client('GET', '/wikis/eng/pages?updated_since=yesterday'), 400, 'invalid_field');
        $this->assertClientError($this->client('GET', '/wikis/eng/pages?page=abc'), 400, 'invalid_field');
    }
}
