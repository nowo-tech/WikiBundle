<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Event;

use DateTimeImmutable;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiTrashRestoreCheckEvent;
use Nowo\WikiBundle\Trash\WikiTrashKind;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.4: the restore check — a refusal reason is plain text, bounded, never empty.
 */
final class WikiTrashRestoreCheckEventTest extends TestCase
{
    public function testTheReasonIsPlainBoundedText(): void
    {
        $event = $this->event();
        self::assertNull($event->refusal());
        self::assertNull($event->actorId());

        $event->refuse("Plan\u{202E} full\n\x07now");
        self::assertSame('Plan full now', $event->refusal());
        $event->refuse("\u{200B}");
        self::assertSame('The restore was refused.', $event->refusal());
        $event->refuse(str_repeat('x', 600));
        self::assertSame(500, mb_strlen((string) $event->refusal()));
    }

    private function event(): WikiTrashRestoreCheckEvent
    {
        $now = new DateTimeImmutable();

        return new WikiTrashRestoreCheckEvent(WikiTrashKind::Page, new WikiSpaceSnapshot('s', 'eng', 'Eng', WikiSpaceOwnerScope::Team, 't', $now, $now), 'b', 'Page', 1);
    }
}
