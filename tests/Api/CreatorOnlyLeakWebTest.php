<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Api\WikiApiWhere;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessResolverInterface;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Security\WikiCreatorOnlyVoter;
use Nowo\WikiBundle\Security\WikiSpaceCreatorOnlyPolicyInterface;
use Nowo\WikiBundle\Space\WikiSpaceAccessModeInterface;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleInterface;
use Nowo\WikiBundle\Tests\Api\App\ApiTeamMembership;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Stub\WikiForeignAdminUser;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;

use function array_column;
use function array_map;

/**
 * 2.7 (WK-CREATOR-ONLY): Ana's creator-only space `vault`, every right of which the host also grants Bob (as a host
 * grants its managers and administrators). Through the API and the web UI, Bob meets a space that does not exist — no
 * name, no count, no hit, no trash entry, no link candidate — while Ana keeps it.
 */
final class CreatorOnlyLeakWebTest extends ApiTestCase
{
    private const BOB = 'secret-bob';

    private const NAME = 'Quarterly layoffs';

    /** @var array<string, mixed> */
    protected static array $wikiConfig = [
        'creator_only'             => ['enabled' => true],
        'team_membership_resolver' => 'app.teams',
        'trash'                    => ['enabled' => true],
        'editor'                   => ['type' => 'milkdown', 'milkdown' => ['link_picker' => ['enabled' => true, 'rate_limiter' => 'limiter.wiki_comments']]],
    ];

    protected static bool $slugLocator = true;

    private WikiSpace $vault;

    protected function setUp(): void
    {
        parent::setUp();
        $em          = $this->em();
        $this->vault = new WikiSpace('vault', self::NAME, WikiSpaceOwnerScope::Team, 'owner-1');
        $this->vault->recordCreator('u-ana');
        $this->vault->changeCreatorOnly(true);
        $em->persist($this->vault);
        $em->flush();
        ApiTestHost::$wikis['vault']           = ['name' => self::NAME];
        ApiTestHost::$grants['u-ana']['vault'] = ApiTestHost::all();
        ApiTestHost::$grants['u-bob']['vault'] = ApiTestHost::all();
        ApiTestHost::$grants['u-bob']['eng']   = ApiTestHost::all();
        $this->token(self::BOB, 'u-bob', WikiApiLevel::Full);
        ApiTeamMembership::$teams = ['u-ana' => ['owner-1'], 'u-bob' => ['owner-1']];
        $this->page($this->vault, 'Layoff plan', 'Names of the people.');
        $this->page($this->eng, 'Layoff rumours', 'Nothing here.');
    }

    public function testTheApiAnswersAsIfTheSpaceDidNotExist(): void
    {
        $bob = $this->json($this->call('GET', '/wikis', self::BOB));
        self::assertNotContains('vault', array_column($bob['wikis'], 'slug'));
        self::assertStringNotContainsString(self::NAME, (string) $this->client->getResponse()->getContent());
        self::assertContains('vault', array_column($this->json($this->call('GET', '/wikis'))['wikis'], 'slug'));

        foreach (['/wikis/vault', '/wikis/vault/pages', '/wikis/vault/tree', '/wikis/vault/trash', '/search?q=layoff&wiki=vault'] as $path) {
            $response = $this->call('GET', $path, self::BOB);
            $this->assertRefusal($response, 404, 'ACCESS_001');
            self::assertStringNotContainsString(self::NAME, (string) $response->getContent(), $path);
        }
        $this->assertRefusal($this->call('POST', '/wikis/vault/pages', self::BOB, ['title' => 'Mine', 'content' => 'x']), 404, 'ACCESS_001');
        self::assertSame(200, $this->call('GET', '/wikis/vault')->getStatusCode());

        $search = $this->json($this->call('GET', '/search?q=layoff', self::BOB));
        self::assertSame(['Layoff rumours'], array_column(array_column($search['hits'], 'page'), 'title'));
        self::assertSame(1, $search['total']);
        self::assertEqualsCanonicalizing(['Layoff plan', 'Layoff rumours'], array_column(array_column($this->json($this->call('GET', '/search?q=layoff'))['hits'], 'page'), 'title'));
    }

    public function testTheWebUiAnswersAsIfTheSpaceDidNotExist(): void
    {
        $this->signIn($this->bob);
        $this->client->request('GET', '/tools/wiki');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $index = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('/tools/wiki/spaces/eng', $index, 'the list is not empty');
        self::assertStringNotContainsString(self::NAME, $index);
        self::assertStringNotContainsString('/tools/wiki/spaces/vault', $index);

        // The same refusal as a space that does not exist (the debug error page would dump the trace, so the
        // exception itself is compared).
        $this->client->catchExceptions(false);
        foreach (['', '/pages/layoff-plan', '/trash', '/export', '/pages/new'] as $suffix) {
            self::assertSame($this->refusal('/tools/wiki/spaces/no-such-space' . $suffix), $this->refusal('/tools/wiki/spaces/vault' . $suffix), $suffix);
        }
        $this->client->catchExceptions(true);

        // The picker answers a missing space with its empty answer, as for any space the editor cannot read.
        $this->client->request('GET', '/tools/wiki/spaces/vault/link-candidates?q=layoff', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame('{"here":[],"others":[]}', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/tools/wiki/search?q=Layoff');
        $search = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Layoff rumours', $search);
        self::assertStringNotContainsString('Layoff plan', $search);
        self::assertStringNotContainsString(self::NAME, $search);

        $this->client->request('GET', '/tools/wiki/spaces/eng/link-candidates?q=layoff', [], [], ['HTTP_ACCEPT' => 'application/json']);
        $candidates = (string) $this->client->getResponse()->getContent();
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), $candidates);
        self::assertStringNotContainsString('Layoff plan', $candidates);
        self::assertStringNotContainsString(self::NAME, $candidates);

        // Ana still has it everywhere.
        $this->signIn($this->ana);
        $this->client->request('GET', '/tools/wiki');
        self::assertStringContainsString(self::NAME, (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/tools/wiki/spaces/vault/pages/layoff-plan');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/tools/wiki/search?q=Layoff');
        self::assertStringContainsString('Layoff plan', (string) $this->client->getResponse()->getContent());
    }

    public function testTheTrashOfTheSpaceIsItsCreatorsOnly(): void
    {
        $lifecycle = self::getContainer()->get(WikiSpaceLifecycleInterface::class);
        self::assertInstanceOf(WikiSpaceLifecycleInterface::class, $lifecycle);
        $lifecycle->trashSpace($this->vault->getId(), WikiUserRefs::fromUser($this->ana));

        $this->signIn($this->bob);
        $this->client->request('GET', '/tools/wiki/spaces/eng/trash');
        self::assertStringNotContainsString(self::NAME, (string) $this->client->getResponse()->getContent());
        self::assertSame([], $this->json($this->call('GET', '/wikis/eng/trash', self::BOB))['batches']);
    }

    /**
     * Audit ZJO-1: a back-office user of another class whose id is Ana's (an Admin #u-ana is not User #u-ana), granted
     * everything by the host: through the API (its own firewall user and token), the services the web UI is built on,
     * the host's ports and the voter, the space does not exist.
     */
    public function testAnotherUserClassWithTheCreatorsIdIsNotTheCreator(): void
    {
        ApiTestHost::$tokens['admin-ana']          = ['user' => 'u-ana', 'level' => WikiApiLevel::Full, 'where' => WikiApiWhere::everything(), 'foreign' => true];
        ApiTestHost::$grants['foreign-u-ana']      = ['eng' => ApiTestHost::all(), 'vault' => ApiTestHost::all()];
        ApiTeamMembership::$teams['foreign-u-ana'] = ['owner-1'];

        $wikis = $this->json($this->call('GET', '/wikis', 'admin-ana'));
        self::assertContains('eng', array_column($wikis['wikis'], 'slug'), 'the token works');
        self::assertNotContains('vault', array_column($wikis['wikis'], 'slug'));
        foreach (['/wikis/vault', '/wikis/vault/pages', '/wikis/vault/trash', '/search?q=Layoff&wiki=vault'] as $path) {
            $response = $this->call('GET', $path, 'admin-ana');
            $this->assertRefusal($response, 404, 'ACCESS_001');
            self::assertStringNotContainsString(self::NAME, (string) $response->getContent(), $path);
        }
        self::assertSame(['Layoff rumours'], array_column(array_column($this->json($this->call('GET', '/search?q=Layoff', 'admin-ana'))['hits'], 'page'), 'title'));

        // The web UI's reach and checker (what its lists, pages, search and picker ask), as wired by the bundle.
        $admin   = new WikiForeignAdminUser('u-ana', 'foreign-u-ana');
        $reach   = self::getContainer()->get(WikiSpaceAccessResolverInterface::class);
        $checker = self::getContainer()->get(WikiSpaceAccessCheckerInterface::class);
        self::assertInstanceOf(WikiSpaceAccessResolverInterface::class, $reach);
        self::assertInstanceOf(WikiSpaceAccessCheckerInterface::class, $checker);
        $vault = $this->wikiEm()->find(WikiSpace::class, $this->vault->getId());
        self::assertInstanceOf(WikiSpace::class, $vault);
        self::assertNotContains('vault', array_map(static fn (WikiSpace $space): string => $space->getSlug(), $reach->listSpacesForUser($admin)));
        self::assertFalse($reach->canAccessSpace($admin, $vault));
        foreach (WikiAction::cases() as $action) {
            self::assertFalse($checker->isGranted($admin, $action, $vault), $action->value);
        }
        self::assertTrue($checker->isGranted($this->ana, WikiAction::View, $vault), 'Ana herself still sees it');

        $policy = self::getContainer()->get(WikiSpaceCreatorOnlyPolicyInterface::class);
        self::assertInstanceOf(WikiSpaceCreatorOnlyPolicyInterface::class, $policy);
        self::assertFalse($policy->isVisibleTo(WikiUserRefs::fromUser($admin), $this->vault->getId()));
        self::assertFalse($policy->isSnapshotVisibleTo(WikiUserRefs::fromUser($admin), WikiSnapshots::space($vault)));
        $decisions = self::getContainer()->get('security.access.decision_manager');
        self::assertInstanceOf(AccessDecisionManagerInterface::class, $decisions);
        self::assertFalse($decisions->decide(new UsernamePasswordToken($admin, 'main', ['ROLE_SUPER_ADMIN']), [WikiCreatorOnlyVoter::VISIBLE], $this->vault->getId()));
        $mode = self::getContainer()->get(WikiSpaceAccessModeInterface::class);
        self::assertInstanceOf(WikiSpaceAccessModeInterface::class, $mode);
        self::assertFalse($mode->canChange($this->vault->getId(), WikiUserRefs::fromUser($admin)));
    }

    public function testTheHostsPortsAndTheVoter(): void
    {
        $policy = self::getContainer()->get(WikiSpaceCreatorOnlyPolicyInterface::class);
        self::assertInstanceOf(WikiSpaceCreatorOnlyPolicyInterface::class, $policy);
        self::assertTrue($policy->isVisibleTo(WikiUserRefs::fromUser($this->ana), $this->vault->getId()));
        self::assertFalse($policy->isVisibleTo(WikiUserRefs::fromUser($this->bob), $this->vault->getId()));

        $mode = self::getContainer()->get(WikiSpaceAccessModeInterface::class);
        self::assertInstanceOf(WikiSpaceAccessModeInterface::class, $mode);
        self::assertTrue($mode->isEnabled());
        self::assertFalse($mode->canChange($this->vault->getId(), WikiUserRefs::fromUser($this->bob)));
        self::assertTrue($mode->canChange($this->vault->getId(), WikiUserRefs::fromUser($this->ana)));

        $decisions = self::getContainer()->get('security.access.decision_manager');
        self::assertInstanceOf(AccessDecisionManagerInterface::class, $decisions);
        self::assertFalse($decisions->decide(new UsernamePasswordToken($this->bob, 'main', ['ROLE_USER', 'ROLE_SUPER_ADMIN']), [WikiCreatorOnlyVoter::VISIBLE], $this->vault->getId()));
        self::assertTrue($decisions->decide(new UsernamePasswordToken($this->ana, 'main', ['ROLE_USER']), [WikiCreatorOnlyVoter::VISIBLE], $this->vault->getId()));
    }

    protected function tearDown(): void
    {
        ApiTeamMembership::$teams = [];
        parent::tearDown();
    }

    /** @return array{class-string, int, string} what a refused GET throws */
    private function refusal(string $path): array
    {
        try {
            $this->client->request('GET', $path);
        } catch (HttpExceptionInterface $exception) {
            self::assertStringNotContainsString(self::NAME, $exception->getMessage());
            self::assertStringNotContainsString('Layoff plan', $exception->getMessage());

            return [$exception::class, $exception->getStatusCode(), $exception->getMessage()];
        }
        self::fail($path . ' answered ' . $this->client->getResponse()->getStatusCode());
    }

    private function signIn(TestUserEntity $user): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($user, 'main');
    }
}
