<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\WikiBundle\Controller\WikiTreeChildrenController;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;

use function array_column;
use function json_decode;
use function strtoupper;

use const JSON_THROW_ON_ERROR;

/**
 * 2.19 (WK-LAZY-TREE): the lazy page tree through a host kernel — the server-rendered open part, `tree/children` with
 * its one 404 for every refusal (no title of a hidden page in any answer), the 406 / 403 answers, and two people in one
 * booted kernel (FrankenPHP worker mode): the rows follow each request's person, never the previous one's.
 */
final class LazyTreeWebTest extends ApiTestCase
{
    /** A title that must never be sent to anyone who may not read it. */
    private const SECRET = 'Acquisition target shortlist';

    /** @var array<string, mixed> */
    protected static array $wikiConfig = [
        'tree' => ['enabled' => true, 'lazy' => true, 'context_menu' => true, 'children_rate_limiter' => 'limiter.wiki_tree_children'],
    ];

    protected static bool $slugLocator = true;

    private WikiPage $root;

    private WikiPage $childA;

    private WikiPage $hidden;

    private WikiPage $elsewhere;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root   = $this->page($this->eng, 'Handbook', 'h');
        $this->childA = $this->page($this->eng, 'Onboarding', 'o', $this->root);
        $this->page($this->eng, 'Payroll', 'p', $this->root);
        $this->page($this->eng, 'First day', 'f', $this->childA);
        $this->hidden = $this->page($this->eng, self::SECRET, 's', $this->root);
        $this->page($this->eng, 'Below the secret', 'b', $this->hidden);
        $this->elsewhere          = $this->page($this->ops, 'Runbooks', 'r');
        ApiTestHost::$hiddenPages = ['acquisition-target-shortlist'];
    }

    public function testTheSidebarRendersTheOpenPartOnly(): void
    {
        $this->signIn($this->ana);
        $this->client->request('GET', '/tools/wiki/spaces/eng');
        $html = (string) $this->client->getResponse()->getContent();

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('data-wiki-tree-lazy', $html);
        self::assertStringContainsString('Handbook', $html);
        self::assertStringNotContainsString('Onboarding', $html, 'children of a closed row are not rendered');
        self::assertStringContainsString('/tools/wiki/spaces/eng/tree/children?parent=' . $this->root->getId(), $html);
        self::assertStringNotContainsString(self::SECRET, $html);

        $this->client->request('GET', '/tools/wiki/spaces/eng/pages/first-day');
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Onboarding', $page, 'the current path is open');
        self::assertStringContainsString('Payroll', $page);
        self::assertStringNotContainsString(self::SECRET, $page);
    }

    public function testChildrenAreABareArrayOfReadableRows(): void
    {
        $this->signIn($this->ana);
        $rows = $this->children($this->root->getId());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(['Onboarding', 'Payroll'], array_column($rows, 'label'));
        self::assertTrue($rows[0]['hasChildren']);
        self::assertSame('/tools/wiki/spaces/eng/tree/children?parent=' . $this->childA->getId(), $rows[0]['childrenUrl']);
        self::assertArrayNotHasKey('hasChildren', $rows[1]);
        self::assertSame('/tools/wiki/spaces/eng/pages/onboarding', $rows[0]['href']);
        self::assertSame(['data-wiki-page-id' => $this->childA->getId()], $rows[0]['itemAttr']);
        self::assertSame('page', $rows[0]['actions']);
        self::assertTrue($rows[0]['draggable']);
        self::assertSame('wiki_page', $rows[0]['dragKind']);
        self::assertSame(['wiki_page' => ['inside', 'between']], $rows[0]['drop']);
        $headers = $this->client->getResponse()->headers;
        self::assertStringContainsString('no-store', (string) $headers->get('Cache-Control'));
        self::assertSame('Cookie', $headers->get('Vary'));

        self::assertSame([], $this->children($this->elsewhere->getId(), 'ops'), 'a readable leaf: an empty array');
    }

    public function testEveryRefusalIsTheSameNotFound(): void
    {
        $this->signIn($this->ana);
        $expected = null;
        foreach ([
            'missing'       => ['eng', '00000000-0000-4000-8000-000000000000'],
            'malformed'     => ['eng', 'not-a-uuid'],
            'upper case'    => ['eng', strtoupper($this->root->getId())],
            'other space'   => ['eng', $this->elsewhere->getId()],
            'hidden'        => ['eng', $this->hidden->getId()],
            'no such space' => ['nope', $this->root->getId()],
        ] as $case => [$space, $parent]) {
            $body = $this->raw($parent, $space);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $case);
            self::assertStringNotContainsString(self::SECRET, $body, $case);
            $expected ??= $body;
            self::assertSame($expected, $body, $case);
        }
        self::assertSame(WikiTreeChildrenController::NOT_FOUND, json_decode($expected, true, 8, JSON_THROW_ON_ERROR));

        $this->client->request('GET', '/tools/wiki/spaces/eng/tree/children', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'no parent');

        // Bob may view eng but not ops: the same answer as a space that does not exist.
        $this->signIn($this->bob);
        self::assertSame($expected, $this->raw($this->elsewhere->getId(), 'ops'));
    }

    public function testTheTransportChecks(): void
    {
        $this->signIn($this->ana);
        $path = '/tools/wiki/spaces/eng/tree/children?parent=' . $this->root->getId();

        $this->client->request('GET', $path, [], [], ['HTTP_ACCEPT' => 'text/html']);
        self::assertSame(406, $this->client->getResponse()->getStatusCode());

        foreach ([['HTTP_SEC_FETCH_SITE' => 'cross-site'], ['HTTP_ORIGIN' => 'https://evil.example']] as $headers) {
            $this->client->request('GET', $path, [], [], ['HTTP_ACCEPT' => 'application/json'] + $headers);
            self::assertSame(403, $this->client->getResponse()->getStatusCode());
        }
        $this->client->request('GET', $path, [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testTwoPeopleInOneBootedKernelGetTheirOwnRows(): void
    {
        foreach ([1, 2] as $round) {
            $this->signIn($this->ana);
            $ana = $this->children($this->root->getId());
            self::assertTrue($ana[0]['draggable'], 'Ana, round ' . $round);
            self::assertSame('page', $ana[0]['actions']);

            $this->signIn($this->bob);
            $bob = $this->children($this->root->getId());
            self::assertSame(['Onboarding', 'Payroll'], array_column($bob, 'label'), 'Bob, round ' . $round);
            self::assertFalse($bob[0]['draggable']);
            self::assertSame('none', $bob[0]['drop']);
            self::assertFalse($bob[0]['actions']);
        }

        // The secret becomes readable for everyone: the next request sees it, nothing was kept from the previous one.
        ApiTestHost::$hiddenPages = [];
        $this->signIn($this->bob);
        self::assertSame([self::SECRET, 'Onboarding', 'Payroll'], array_column($this->children($this->root->getId()), 'label'));
        ApiTestHost::$grants['u-bob']['eng'] = [WikiAction::View];
        self::assertSame(['Below the secret'], array_column($this->children($this->hidden->getId()), 'label'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function children(string $parent, string $space = 'eng'): array
    {
        $raw = $this->raw($parent, $space);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $raw);
        $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /* @var list<array<string, mixed>> $decoded */
        return $decoded;
    }

    private function raw(string $parent, string $space): string
    {
        $this->client->request('GET', '/tools/wiki/spaces/' . $space . '/tree/children?parent=' . $parent, [], [], ['HTTP_ACCEPT' => 'application/json']);

        return (string) $this->client->getResponse()->getContent();
    }

    private function signIn(TestUserEntity $user): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($user, 'main');
    }
}
