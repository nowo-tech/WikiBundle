<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Event;

use Nowo\WikiBundle\Trash\WikiTrashKind;
use Nowo\WikiBundle\Trash\WikiTrashRestoreRefusedException;
use Nowo\WikiBundle\User\WikiUserId;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;

use function mb_scrub;
use function mb_substr;
use function preg_replace;
use function trim;

/**
 * 2.4: {@see WikiEvents::TRASH_RESTORE_CHECK} — a batch is about to come back from the trash (a page and its sub-pages,
 * or a space). A listener may {@see self::refuse()} it (a plan limit: pages or spaces per plan); the restore then throws
 * {@see WikiTrashRestoreRefusedException} with the reason and writes nothing. Dispatched before the restore, from every
 * path (the trash page, the REST API, a host call), after the rights were checked.
 */
final class WikiTrashRestoreCheckEvent
{
    private ?string $refusal = null;

    /**
     * @param WikiTrashKind $kind a page batch or a space
     * @param WikiSpaceSnapshot $space the space of the batch (the trashed space itself for a space batch)
     * @param string $batchId the batch
     * @param string $title the root page's title, or the space's name
     * @param int $pageCount pages that come back (a space: its pages, those already in the page trash with their own
     *                       batch left out — they stay in the trash; audit ZHB-L-3)
     * @param object|null $actor the person restoring (null: a trusted call)
     */
    public function __construct(
        public readonly WikiTrashKind $kind,
        public readonly WikiSpaceSnapshot $space,
        public readonly string $batchId,
        public readonly string $title,
        public readonly int $pageCount,
        public readonly ?object $actor = null,
    ) {
    }

    /** Longest reason kept, in characters. */
    public const MAX_REASON = 500;

    /**
     * Refuses the restore; the reason is shown to the person (plain text: invalid UTF-8 is scrubbed, control and format
     * characters go, at most {@see self::MAX_REASON} characters; an empty reason reads "The restore was refused.").
     */
    public function refuse(string $reason): void
    {
        $text = trim((string) preg_replace(['/[\p{Cc}\p{Zl}\p{Zp}]+/u', '/\p{Cf}+/u'], [' ', ''], mb_scrub($reason, 'UTF-8')));
        // @igor-ignore - Request-scoped event, created per dispatch and excluded from the services; no worker state.
        $this->refusal = $text === '' ? 'The restore was refused.' : mb_substr($text, 0, self::MAX_REASON);
    }

    /** The reason of a refusal, or null when the restore may go on. */
    public function refusal(): ?string
    {
        return $this->refusal;
    }

    /** The actor's id (`getId()` as a string; null without an actor or an id). */
    public function actorId(): ?string
    {
        return WikiUserId::of($this->actor);
    }
}
