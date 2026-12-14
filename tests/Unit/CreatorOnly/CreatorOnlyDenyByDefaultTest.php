<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\CreatorOnly;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessResolverInterface;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Security\WikiArchivedSpaceAccessChecker;
use Nowo\WikiBundle\Security\WikiCreatorOnlySpaceAccessChecker;
use Nowo\WikiBundle\Security\WikiCreatorOnlySpaceReach;
use Nowo\WikiBundle\Security\WikiCreatorOnlyViewer;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\FixedSpaceLocator;
use Nowo\WikiBundle\User\WikiRefUser;
use Nowo\WikiBundle\User\WikiUserClassPolicy;
use Nowo\WikiBundle\ValueObject\WikiStoredUserRef;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_filter;
use function array_map;

/**
 * 2.7 (WK-CREATOR-ONLY): deny by default, per actor kind. The host's checker grants every action to every actor (as a
 * host does for its space managers, organisation / project / instance administrators and its API / MCP / console
 * callers); on a creator-only space only the creator keeps any of them — on the space and on its pages, archived or
 * not — and the reach never lists the space for anyone else.
 */
final class CreatorOnlyDenyByDefaultTest extends TestCase
{
    private const CREATOR = 'u-creator';

    /**
     * Every actor kind but the creator.
     *
     * @return iterable<string, array{UserInterface}>
     */
    public static function others(): iterable
    {
        yield 'space manager' => [new TestUser('u-manager', 'manager@example.test', ['ROLE_USER'])];
        yield 'organisation admin granting themselves' => [new TestUser('u-org-admin', 'org-admin@example.test', ['ROLE_USER', 'ROLE_ORG_ADMIN'])];
        yield 'project admin / owner' => [new TestUser('u-project-owner', 'owner@example.test', ['ROLE_USER', 'ROLE_PROJECT_ADMIN'])];
        yield 'instance admin' => [new TestUser('u-root', 'root@example.test', ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN', 'ROLE_ALLOWED_TO_SWITCH'])];
        yield 'API token acting as someone else' => [new WikiRefUser(WikiUserRef::ofId(TestUser::class, 'u-api-bot', 'api-bot', ['ROLE_API']))];
        yield 'MCP / console acting as someone else' => [new WikiRefUser(WikiUserRefs::fromUser(new WikiStoredUserRef('u-mcp')))];
        yield 'look-alike of the creator id' => [new TestUser('U-Creator', 'creator@example.test')];
        yield 'creator id with a trailing space' => [new TestUser(self::CREATOR . ' ', 'creator@example.test')];
        yield 'user without an id' => [new class implements UserInterface {
            public function getUserIdentifier(): string
            {
                return 'anonymous';
            }

            public function getRoles(): array
            {
                return ['ROLE_SUPER_ADMIN'];
            }

            public function eraseCredentials(): void
            {
            }
        }];
        yield 'same identifier, other id' => [new TestUser('u-other', 'creator@example.test')];
        // Audit ZJO-1: another user class with the creator's id (an Admin #7 is not User #7).
        yield 'other user class, same id' => [new class(self::CREATOR) implements UserInterface {
            public function __construct(private readonly string $id)
            {
            }

            public function getId(): string
            {
                return $this->id;
            }

            public function getUserIdentifier(): string
            {
                return 'admin';
            }

            public function getRoles(): array
            {
                return ['ROLE_SUPER_ADMIN'];
            }

            public function eraseCredentials(): void
            {
            }
        }];
        yield 'API / MCP reference of another class, same id' => [new WikiRefUser(WikiUserRef::ofId('App\\Entity\\Admin', self::CREATOR, 'admin', ['ROLE_SUPER_ADMIN']))];
    }

    private function space(bool $archived = false): WikiSpace
    {
        $space = new WikiSpace('vault', 'Operations vault', WikiSpaceOwnerScope::Team, 'org-1');
        $space->recordCreator(self::CREATOR);
        $space->changeCreatorOnly(true);
        if ($archived) {
            $space->changeArchived(true);
        }

        return $space;
    }

    /** `user_class` TestUser, as the bundle's viewer id (audit ZJO-1: other classes are nobody). */
    private function viewer(): WikiCreatorOnlyViewer
    {
        return new WikiCreatorOnlyViewer(new WikiUserClassPolicy(TestUser::class));
    }

    private function checker(): WikiCreatorOnlySpaceAccessChecker
    {
        // The bundle's chain: creator-only rule around the archived rule around a host checker that grants everything.
        return new WikiCreatorOnlySpaceAccessChecker(new WikiArchivedSpaceAccessChecker(new CallbackSpaceAccessChecker(static fn (): bool => true)), $this->viewer());
    }

    #[DataProvider('others')]
    public function testEveryActionIsRefusedToEveryoneButTheCreator(UserInterface $actor): void
    {
        foreach ([false, true] as $archived) {
            $space = $this->space($archived);
            $page  = new WikiPage($space, 'runbook', 'Runbook');
            foreach (WikiAction::cases() as $action) {
                self::assertFalse($this->checker()->isGranted($actor, $action, $space), $action->value);
                self::assertFalse($this->checker()->isGranted($actor, $action, $space, $page), $action->value . ' on a page');
            }
        }
    }

    #[DataProvider('others')]
    public function testTheSpaceAnswersAsAMissingOneAndIsNeverListed(UserInterface $actor): void
    {
        $space = $this->space();
        $guard = new WikiSpaceGuard(new FixedSpaceLocator($space), $this->checker());

        try {
            $guard->requireSpace($actor, 'vault');
            self::fail('A creator-only space opened for someone else.');
        } catch (NotFoundHttpException $exception) {
            self::assertSame('Space not found.', $exception->getMessage());
        }
        self::assertSame([], array_filter($guard->grants($actor, $space)));

        $reach = new WikiCreatorOnlySpaceReach($this->reachOf($space), $this->viewer());
        self::assertSame([], $reach->listSpacesForUser($actor));
        self::assertFalse($reach->canAccessSpace($actor, $space));
        self::assertFalse(WikiSnapshots::space($space)->isVisibleToViewerId($this->viewer()->idOf($actor)));
        self::assertFalse(WikiSnapshots::space($space)->isVisibleToViewerId($this->viewer()->idOf(WikiUserRefs::fromUser($actor))));
    }

    public function testTheCreatorKeepsWhatTheHostGrants(): void
    {
        $creator = new TestUser(self::CREATOR, 'creator@example.test');
        $space   = $this->space();
        foreach (WikiAction::cases() as $action) {
            self::assertTrue($this->checker()->isGranted($creator, $action, $space), $action->value);
        }
        // The host's own rules still apply to the creator (a creator the host no longer lets in stays out).
        $closed = new WikiCreatorOnlySpaceAccessChecker(new CallbackSpaceAccessChecker(static fn (): bool => false), $this->viewer());
        self::assertFalse($closed->isGranted($creator, WikiAction::View, $space));

        $other = new WikiSpace('open', 'Open', WikiSpaceOwnerScope::Team, 'org-1');
        $reach = new WikiCreatorOnlySpaceReach($this->reachOf($space, $other), $this->viewer());
        self::assertSame(['vault', 'open'], array_map(static fn (WikiSpace $s): string => $s->getSlug(), $reach->listSpacesForUser($creator)));
        self::assertTrue($reach->canAccessSpace($creator, $space));
        self::assertTrue(WikiSnapshots::space($space)->isVisibleToViewerId($this->viewer()->idOf(WikiUserRefs::fromUser($creator))));
        // The same person through a reference of its class (API / MCP) or a stored id.
        self::assertSame(self::CREATOR, $this->viewer()->idOf(new WikiRefUser(WikiUserRef::ofId(TestUser::class, self::CREATOR))));
        self::assertSame(self::CREATOR, $this->viewer()->idOf(new WikiStoredUserRef(self::CREATOR)));
        self::assertSame(self::CREATOR, $this->viewer()->idOf(WikiUserRefs::fromUser(new WikiStoredUserRef(self::CREATOR))));
        // Without a class policy nobody is the creator (deny by default), and null is nobody.
        self::assertNull((new WikiCreatorOnlyViewer())->idOf($creator));
        self::assertNull($this->viewer()->idOf(null));
        self::assertFalse((new WikiCreatorOnlySpaceAccessChecker(new CallbackSpaceAccessChecker(static fn (): bool => true)))->isGranted($creator, WikiAction::View, $space));
    }

    #[DataProvider('others')]
    public function testASpaceThatIsNotCreatorOnlyIsLeftToTheHost(UserInterface $actor): void
    {
        $space = new WikiSpace('open', 'Open', WikiSpaceOwnerScope::Team, 'org-1');
        $space->recordCreator(self::CREATOR);
        self::assertTrue($this->checker()->isGranted($actor, WikiAction::Manage, $space));
        $reach = new WikiCreatorOnlySpaceReach($this->reachOf($space), $this->viewer());
        self::assertSame([$space], $reach->listSpacesForUser($actor));
        self::assertTrue($reach->canAccessSpace($actor, $space));
    }

    private function reachOf(WikiSpace ...$spaces): WikiSpaceAccessResolverInterface
    {
        return new class($spaces) implements WikiSpaceAccessResolverInterface {
            /** @param list<WikiSpace> $spaces */
            public function __construct(private readonly array $spaces)
            {
            }

            public function listSpacesForUser(UserInterface $user): array
            {
                return $this->spaces;
            }

            public function canAccessSpace(UserInterface $user, WikiSpace $space): bool
            {
                return true;
            }
        };
    }
}
