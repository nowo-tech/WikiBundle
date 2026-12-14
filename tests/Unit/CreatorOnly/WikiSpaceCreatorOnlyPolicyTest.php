<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\CreatorOnly;

use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Repository\WikiSpaceRepositoryInterface;
use Nowo\WikiBundle\Security\WikiCreatorOnlyVoter;
use Nowo\WikiBundle\Security\WikiSpaceCreatorOnlyPolicy;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * 2.7: the host's port ({@see WikiSpaceCreatorOnlyPolicy}) and the `NOWO_WIKI_SPACE_VISIBLE` voter: the creator-only
 * rule by space id or snapshot, deny by default (unknown space, viewer without an id, look-alike ids).
 */
final class WikiSpaceCreatorOnlyPolicyTest extends TestCase
{
    private WikiSpace $vault;

    private WikiSpace $open;

    private WikiSpaceCreatorOnlyPolicy $policy;

    protected function setUp(): void
    {
        $this->vault = new WikiSpace('vault', 'Vault', WikiSpaceOwnerScope::Team, 'org');
        $this->vault->recordCreator('u-1');
        $this->vault->changeCreatorOnly(true);
        $this->open = new WikiSpace('open', 'Open', WikiSpaceOwnerScope::Team, 'org');
        $spaces     = [$this->vault->getId() => $this->vault, $this->open->getId() => $this->open];
        $repository = $this->createStub(WikiSpaceRepositoryInterface::class);
        $repository->method('findById')->willReturnCallback(static fn (string $id): ?WikiSpace => $spaces[$id] ?? null);
        // A look-alike id is answered with another row's id (a folding collation): it must not count.
        $repository->method('findByIds')->willReturnCallback(static function (array $ids) use ($spaces): array {
            $found = [];
            foreach ($ids as $id) {
                $found[$id] = $spaces[$id] ?? $spaces[strtolower($id)] ?? null;
            }

            return array_filter($found);
        });
        $this->policy = new WikiSpaceCreatorOnlyPolicy($repository);
    }

    public function testTheRuleById(): void
    {
        $creator = WikiUserRef::ofId(TestUser::class, 'u-1');
        $other   = WikiUserRef::ofId(TestUser::class, 'u-2');

        self::assertTrue($this->policy->isVisibleTo($creator, $this->vault->getId()));
        self::assertFalse($this->policy->isVisibleTo($other, $this->vault->getId()));
        self::assertFalse($this->policy->isVisibleTo(null, $this->vault->getId()));
        self::assertTrue($this->policy->isVisibleTo($other, $this->open->getId()));
        self::assertTrue($this->policy->isVisibleTo(null, $this->open->getId()));
        self::assertFalse($this->policy->isVisibleTo($creator, 'missing'), 'an unknown space is not visible');
    }

    public function testTheRuleOverAList(): void
    {
        $ids = [$this->vault->getId(), $this->open->getId(), 'missing', strtoupper($this->open->getId()), $this->open->getId()];

        self::assertSame([$this->vault->getId(), $this->open->getId()], $this->policy->visibleSpaceIds(WikiUserRef::ofId(TestUser::class, 'u-1'), $ids));
        self::assertSame([$this->open->getId()], $this->policy->visibleSpaceIds(WikiUserRef::ofId(TestUser::class, 'u-2'), $ids));
        self::assertSame([], $this->policy->visibleSpaceIds(null, []));
    }

    public function testTheVoter(): void
    {
        $voter   = new WikiCreatorOnlyVoter($this->policy);
        $creator = new UsernamePasswordToken(new TestUser('u-1', 'one'), 'main', ['ROLE_USER']);
        $admin   = new UsernamePasswordToken(new TestUser('u-2', 'admin', ['ROLE_SUPER_ADMIN']), 'main', ['ROLE_SUPER_ADMIN']);
        $vault   = WikiSnapshots::space($this->vault);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($creator, $vault, [WikiCreatorOnlyVoter::VISIBLE]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($admin, $vault, [WikiCreatorOnlyVoter::VISIBLE]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($creator, $this->vault->getId(), [WikiCreatorOnlyVoter::VISIBLE]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($admin, $this->vault->getId(), [WikiCreatorOnlyVoter::VISIBLE]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), $vault, [WikiCreatorOnlyVoter::VISIBLE]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($admin, $this->open->getId(), [WikiCreatorOnlyVoter::VISIBLE]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($admin, $vault, ['ROLE_USER']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($admin, 42, [WikiCreatorOnlyVoter::VISIBLE]));
    }
}
