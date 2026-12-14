<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Security\WikiCreatorOnlyVoter;
use Nowo\WikiBundle\Security\WikiSpaceCreatorOnlyPolicyInterface;
use Nowo\WikiBundle\Space\WikiSpaceAccessModeInterface;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleInterface;
use Nowo\WikiBundle\Tests\Api\App\ApiTeamMembership;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;

use function array_column;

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

        foreach (['/tools/wiki/spaces/vault', '/tools/wiki/spaces/vault/pages/layoff-plan', '/tools/wiki/spaces/vault/trash', '/tools/wiki/spaces/vault/export', '/tools/wiki/spaces/vault/pages/new'] as $path) {
            $this->client->request('GET', $path);
            $response = $this->client->getResponse();
            self::assertContains($response->getStatusCode(), [403, 404], $path);
            self::assertStringNotContainsString(self::NAME, (string) $response->getContent(), $path);
            self::assertStringNotContainsString('Layoff plan', (string) $response->getContent(), $path);
        }

        // The picker answers a missing space with its empty answer, as for any space the editor cannot read.
        $this->client->request('GET', '/tools/wiki/spaces/vault/link-candidates?q=layoff', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame('{"here":[],"others":[]}', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/tools/wiki/search?q=layoff');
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
        $this->client->request('GET', '/tools/wiki/search?q=layoff');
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

    private function signIn(TestUserEntity $user): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($user, 'main');
    }
}
