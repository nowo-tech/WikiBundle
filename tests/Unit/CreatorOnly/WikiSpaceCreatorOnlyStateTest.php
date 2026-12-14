<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\CreatorOnly;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiSpaceAccessChange;
use Nowo\WikiBundle\Event\WikiSpaceAccessChangedEvent;
use Nowo\WikiBundle\Port\WikiSnapshots;
use Nowo\WikiBundle\Space\WikiSpaceStateException;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;

/**
 * 2.7: the creator-only state of a space row, its snapshot and the access change values.
 */
final class WikiSpaceCreatorOnlyStateTest extends TestCase
{
    public function testANewSpaceHasNoCreatorAndIsOpen(): void
    {
        $space = new WikiSpace('s', 'S', WikiSpaceOwnerScope::Team, 't');

        self::assertNull($space->getCreatorId());
        self::assertFalse($space->isCreatorOnly());
        self::assertFalse($space->isCreator('u-1'));
        self::assertFalse($space->isCreator(null));
        self::assertFalse($space->isHiddenFrom(null));
    }

    public function testTheCreatorIsRecordedOnceAndComparedByteForByte(): void
    {
        $space = new WikiSpace('s', 'S', WikiSpaceOwnerScope::Team, 't');
        $space->recordCreator('u-1');

        self::assertSame('u-1', $space->getCreatorId());
        self::assertTrue($space->isCreator('u-1'));
        self::assertFalse($space->isCreator('U-1'));
        self::assertFalse($space->isCreator(null));

        $this->expectException(InvalidArgumentException::class);
        $space->recordCreator('u-2');
    }

    public function testAnEmptyCreatorIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new WikiSpace('s', 'S', WikiSpaceOwnerScope::Team, 't'))->recordCreator('');
    }

    public function testTheModeNeedsACreatorAndTakesThePublicationBack(): void
    {
        $space = new WikiSpace('s', 'S', WikiSpaceOwnerScope::Team, 't');
        try {
            $space->changeCreatorOnly(true);
            self::fail('A space without a creator became creator-only.');
        } catch (InvalidArgumentException) {
            self::assertFalse($space->isCreatorOnly());
        }

        $space->recordCreator('u-1');
        $space->changePublished(true);
        $space->changeCreatorOnly(true);
        self::assertTrue($space->isCreatorOnly());
        self::assertFalse($space->isPublished());
        self::assertTrue($space->isHiddenFrom('u-2'));
        self::assertTrue($space->isHiddenFrom(null));
        self::assertFalse($space->isHiddenFrom('u-1'));

        $space->changeCreatorOnly(false);
        self::assertFalse($space->isCreatorOnly());
        self::assertFalse($space->isHiddenFrom('u-2'));
    }

    public function testTheOperatorNamesAnotherCreator(): void
    {
        $space = new WikiSpace('s', 'S', WikiSpaceOwnerScope::Team, 't');
        $space->recordCreator('u-1');
        $space->changeCreatorOnly(true);
        $space->changeCreator('u-2');

        self::assertSame('u-2', $space->getCreatorId());
        self::assertTrue($space->isCreatorOnly());
        self::assertTrue($space->isHiddenFrom('u-1'));

        $this->expectException(InvalidArgumentException::class);
        $space->changeCreator('');
    }

    public function testTheSnapshotCarriesTheModeAndAnswersTheRule(): void
    {
        $space = new WikiSpace('s', 'S', WikiSpaceOwnerScope::Team, 't');
        $space->recordCreator('u-1');
        $open = WikiSnapshots::space($space);
        self::assertSame('u-1', $open->creatorId);
        self::assertFalse($open->creatorOnly);
        self::assertTrue($open->isVisibleTo(null));

        $space->changeCreatorOnly(true);
        $closed = WikiSnapshots::space($space);
        self::assertTrue($closed->creatorOnly);
        self::assertTrue($closed->isVisibleTo(WikiUserRef::ofId('App\\User', 'u-1')));
        self::assertFalse($closed->isVisibleTo(WikiUserRef::ofId('App\\User', 'u-2')));
        self::assertFalse($closed->isVisibleTo(new WikiUserRef('App\\User', null, 'u-1')));
        self::assertFalse($closed->isVisibleTo(null));

        $event = new WikiSpaceAccessChangedEvent(WikiSpaceAccessChange::CreatorOnlyEnabled, $closed->id, WikiUserRef::ofId('App\\User', 'u-1'), ['creator_only' => false], ['creator_only' => true], $closed, new DateTimeImmutable());
        self::assertSame('u-1', $event->actorId());
        self::assertTrue($event->isCreatorOnly());
        $anonymous = new WikiSpaceAccessChangedEvent(WikiSpaceAccessChange::Deleted, $closed->id, null, [], [], null, new DateTimeImmutable());
        self::assertNull($anonymous->actorId());
        self::assertFalse($anonymous->isCreatorOnly());
    }

    public function testOnlyTheGrantChangesAreTheHosts(): void
    {
        foreach (WikiSpaceAccessChange::cases() as $change) {
            self::assertSame(str_starts_with($change->value, 'grant_'), $change->isGrantChange(), $change->value);
        }
    }

    public function testACreatorOnlySpaceIsNeverPublished(): void
    {
        $exception = new WikiSpaceStateException(WikiSpaceStateException::CREATOR_ONLY);

        self::assertSame('creator_only', $exception->reason);
        self::assertSame('A creator-only space cannot be published.', $exception->getMessage());
    }
}
