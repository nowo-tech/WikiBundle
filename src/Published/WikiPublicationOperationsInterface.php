<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Published;

use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Space\WikiSpaceAccessDeniedException;
use Nowo\WikiBundle\Space\WikiSpaceNotFoundException;
use Nowo\WikiBundle\Space\WikiSpaceStateException;
use Nowo\WikiBundle\Space\WikiSpaceVersionConflictException;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;

/**
 * 2.3 (`published_spaces`): publish and unpublish a space (the knowledge-base switch) and mark pages published.
 *
 * The right is the space's `Manage` (a person who cannot see the space gets "not found"), overridable by a
 * `nowo_wiki.space.access_check` listener with the actions `publish`, `unpublish`, `publish_page` and `unpublish_page`.
 * Without an actor (a console command, a trusted job) the check is skipped. Each call is one unit of work on the
 * wiki's runner with the row locked; a repeated call that changes nothing writes nothing and announces nothing. With an
 * expected version that is not the current one nothing is written (409 without `Retry-After` in an API). Lock waits and
 * deadlocks surface as the runner's conflicts (`CONFLICT_001` / `CONFLICT_002`, 409 with `Retry-After`); the host
 * entity manager is never cleared, reset or closed.
 *
 * After a commit: an info log line (ids only) and the event (`nowo_wiki.space.published`, `.space.unpublished`,
 * `.page.published`, `.page.unpublished`). Stateless (worker mode).
 */
interface WikiPublicationOperationsInterface
{
    /**
     * @throws WikiSpaceAccessDeniedException|WikiSpaceNotFoundException|WikiSpaceStateException|WikiSpaceVersionConflictException
     */
    public function publishSpace(string $spaceId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiSpaceSnapshot;

    /**
     * @throws WikiSpaceAccessDeniedException|WikiSpaceNotFoundException|WikiSpaceVersionConflictException
     */
    public function unpublishSpace(string $spaceId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiSpaceSnapshot;

    /**
     * @param int|null $expectedVersion the page's publish version the caller read ({@see WikiPagePublication::$version})
     *
     * @throws WikiPageNotFoundException|WikiPublishVersionConflictException|WikiSpaceAccessDeniedException|WikiSpaceNotFoundException|WikiSpaceStateException
     */
    public function publishPage(string $pageId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiPagePublication;

    /**
     * @throws WikiPageNotFoundException|WikiPublishVersionConflictException|WikiSpaceAccessDeniedException|WikiSpaceNotFoundException
     */
    public function unpublishPage(string $pageId, ?WikiUserRef $actor = null, ?int $expectedVersion = null): WikiPagePublication;

    /**
     * The page's publication state (no access check beyond the page existing; for an editor's switch).
     *
     * @throws WikiPageNotFoundException
     */
    public function pagePublication(string $pageId): WikiPagePublication;
}
