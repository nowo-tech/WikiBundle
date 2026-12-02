<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\ORM\ORMInvalidArgumentException;
use InvalidArgumentException;
use Nowo\WikiBundle\Api\WikiApiLevel;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Event\WikiApiWriteEvent;
use Nowo\WikiBundle\Service\WikiPageArchivedException;
use Nowo\WikiBundle\Service\WikiSlugTakenException;
use Nowo\WikiBundle\Tests\Api\App\ApiAuditRecorder;
use Nowo\WikiBundle\Tests\Api\App\ApiPageRepository;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Tests\Support\RecordingQuotaListener;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function array_column;
use function array_filter;
use function array_map;
use function count;
use function file_put_contents;
use function str_repeat;
use function sys_get_temp_dir;
use function tempnam;

/**
 * 1.24 (spec 218 FR-021 – FR-030, SC-004): page writes through the API.
 */
final class ApiPageWriteTest extends ApiTestCase
{
    public function testTheTrashRoutesAnswer404WithoutTheTrash(): void
    {
        // 2.4: `trash.enabled` is off in this kernel.
        $page = $this->page($this->eng, 'Guide', 'x');

        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $page->getId() . '/trash'), 404, 'ACCESS_001');
        $this->assertRefusal($this->call('GET', '/wikis/eng/trash'), 404, 'ACCESS_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/trash/00000000-0000-4000-8000-000000000000/restore'), 404, 'ACCESS_001');
        self::assertSame(200, $this->call('GET', '/wikis/eng/pages/' . $page->getId())->getStatusCode());
    }

    public function testCreateAnswers201WithThePageAndAudits(): void
    {
        $response = $this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'Runbook', 'content_markdown' => '# Steps', 'colour' => 'red']);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $page = $this->json($response);
        self::assertSame('runbook', $page['slug']);
        self::assertSame(1, $page['revision']);
        self::assertSame('# Steps', $page['content_markdown']);
        self::assertSame([['field' => 'colour', 'reason' => 'unknown']], $page['warnings']);
        self::assertCount(1, ApiAuditRecorder::$events);
        self::assertSame('page.create', ApiAuditRecorder::$events[0]->operation);
        self::assertSame($page['id'], ApiAuditRecorder::$events[0]->pageId);
        self::assertSame(['title', 'content_markdown'], ApiAuditRecorder::$events[0]->changedFields);
        self::assertSame('page_create', RecordingQuotaListener::$seen[0]->action);
        // The page's events and the audit fire once nothing is open any more.
        self::assertSame([['page_saved', 0], ['api_write', 0]], ApiAuditRecorder::$heard);
    }

    public function testCreateRefusals(): void
    {
        $this->page($this->eng, 'Runbook', 'x');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'Other', 'slug' => 'runbook']), 409, 'WIKI_003');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'Other', 'slug' => 'Bad Slug']), 400, 'INPUT_002');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => '  ']), 400, 'INPUT_002');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'x', 'content_markdown' => 7]), 400, 'INPUT_002');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, '{"title":'), 400, 'INPUT_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, '["title"]'), 400, 'INPUT_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'x', 'content_markdown' => str_repeat('*a* ', 20000)]), 413, 'WIKI_TOO_LARGE');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'x', 'parent' => '00000000-0000-4000-8000-000000000000']), 404, 'ACCESS_001');

        RecordingQuotaListener::$denyWith = 'Your plan allows 10 pages.';
        $refused                          = $this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'Over']);
        $this->assertRefusal($refused, 403, 'PLAN_002');
        self::assertSame('Your plan allows 10 pages.', $this->json($refused)['err']);
        self::assertSame([], ApiAuditRecorder::$events);
    }

    public function testLevelPersonAndArchivedWiki(): void
    {
        $this->token('reader', 'u-ana', WikiApiLevel::Read);
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', 'reader', ['title' => 'x']), 403, 'TOKEN_001');
        $this->token('bob', 'u-bob', WikiApiLevel::Edit);
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', 'bob', ['title' => 'x']), 403, 'ACCESS_002');
        ApiTestHost::$wikis['eng']['archived'] = true;
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'x']), 403, 'WIKI_002');
    }

    public function testAParentNeedsTheEditRight(): void
    {
        $guide = $this->page($this->eng, 'Guide', 'x');
        $child = $this->json($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'Child', 'parent' => $guide->getId()]));
        self::assertSame($guide->getId(), $child['parent']);

        ApiTestHost::$grants['u-ana']['eng'] = [WikiAction::View, WikiAction::Create];
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'Other', 'parent' => $guide->getId()]), 403, 'ACCESS_002');
    }

    public function testTheFirstWriteOfAWikiNobodyOpenedCreatesIt(): void
    {
        ApiTestHost::$wikis['fresh']           = ['unopened' => true];
        ApiTestHost::$grants['u-ana']['fresh'] = ApiTestHost::all();

        $page = $this->json($this->call('POST', '/wikis/fresh/pages', self::ANA, ['title' => 'First']));

        self::assertSame('fresh', $page['wiki']);
        self::assertSame(['fresh'], ApiTestHost::$provisioned);
    }

    public function testUpdateFromTheCurrentRevision(): void
    {
        $page = $this->page($this->eng, 'Runbook', 'one');
        $path = '/wikis/eng/pages/' . $page->getId();

        $saved = $this->json($this->call('PUT', $path, self::ANA, ['content_markdown' => 'two', 'base_revision' => 1]));
        self::assertSame(2, $saved['revision']);
        self::assertSame('two', $saved['content_markdown']);
        self::assertSame('Runbook', $saved['title']);
        self::assertSame(['content_markdown'], ApiAuditRecorder::$events[0]->changedFields);

        // The same title and body again: 200 with that revision, nothing added, nothing audited (FR-023).
        $same = $this->json($this->call('PUT', $path, self::ANA, ['content_markdown' => 'two', 'base_revision' => 2]));
        self::assertSame(2, $same['revision']);
        self::assertCount(1, ApiAuditRecorder::$events);

        $renamed = $this->json($this->call('PUT', $path, self::ANA, ['title' => 'Runbook v2', 'content_markdown' => 'two', 'base_revision' => 2]));
        self::assertSame(3, $renamed['revision']);
        self::assertSame(['title', 'content_markdown'], ApiAuditRecorder::$events[1]->changedFields);
    }

    public function testAStaleBaseRevisionIsAConflictNamingTheCurrentOne(): void
    {
        $page = $this->page($this->eng, 'Runbook', 'one');
        $em   = $this->em();
        $this->pages()->saveRevision($this->wikiEm()->find(WikiPage::class, $page->getId()) ?? $page, 'Runbook', 'theirs', $em->find(TestUserEntity::class, 'u-bob') ?? $this->bob, WikiPageRevision::FORMAT_MARKDOWN);

        $response = $this->call('PUT', '/wikis/eng/pages/' . $page->getId(), self::ANA, ['content_markdown' => 'mine', 'base_revision' => 1]);

        $this->assertRefusal($response, 409, 'WIKI_REVISION_CONFLICT');
        $body = $this->json($response);
        self::assertSame(2, $body['current_revision']);
        self::assertNull($body['updated_by']['id']);
        self::assertStringStartsWith('Editor ', $body['updated_by']['name']);
        self::assertIsInt($body['updated_at']);
        self::assertSame([], ApiAuditRecorder::$events);
        self::assertSame('theirs', $this->json($this->call('GET', '/wikis/eng/pages/' . $page->getId()))['content_markdown']);
    }

    public function testUpdateRefusals(): void
    {
        $page = $this->page($this->eng, 'Runbook', 'one');
        $path = '/wikis/eng/pages/' . $page->getId();

        $this->assertRefusal($this->call('PUT', $path, self::ANA, ['content_markdown' => 'two']), 422, 'INPUT_004');
        $this->assertRefusal($this->call('PUT', $path, self::ANA, ['content_markdown' => 'two', 'base_revision' => '1']), 422, 'INPUT_004');
        $this->assertRefusal($this->call('PUT', $path, self::ANA, ['base_revision' => 1]), 400, 'INPUT_002');
        $this->assertRefusal($this->call('PUT', $path, self::ANA, ['content_markdown' => ' ', 'base_revision' => 1]), 422, 'WIKI_EMPTY_BODY');
        self::assertSame(2, $this->json($this->call('PUT', $path, self::ANA, ['content_markdown' => '', 'base_revision' => 1, 'allow_empty' => true]))['revision']);
        $this->token('bob', 'u-bob', WikiApiLevel::Edit);
        $this->assertRefusal($this->call('PUT', $path, 'bob', ['content_markdown' => 'x', 'base_revision' => 2]), 403, 'ACCESS_002');
    }

    public function testRacesUnderTheLock(): void
    {
        $page = $this->page($this->eng, 'Runbook', 'one');
        $path = '/wikis/eng/pages/' . $page->getId();
        $sql  = static fn (): Connection => self::getContainer()->get('doctrine.dbal.default_connection');

        // Archived by someone else between the checks and the lock.
        ApiTestHost::$race = static function (WikiPage $target) use ($sql): void {
            $sql()->executeStatement('UPDATE wiki_pages SET archived_at = ? WHERE id = ?', ['2026-11-08 10:00:00', $target->getId()]);
        };
        $this->assertRefusal($this->call('PUT', $path, self::ANA, ['content_markdown' => 'two', 'base_revision' => 1]), 409, 'WIKI_PAGE_ARCHIVED');
        $sql()->executeStatement('UPDATE wiki_pages SET archived_at = NULL WHERE id = ?', [$page->getId()]);

        // A revision left behind that never became current (a save that died between its writes): stepped over (IF-I14).
        ApiTestHost::$race = static function (WikiPage $target) use ($sql): void {
            $sql()->insert('wiki_page_revisions', ['id' => '00000000-0000-4000-8000-0000000000aa', 'page_id' => $target->getId(), 'revision_number' => 2, 'content_html' => '<p>x</p>', 'author_id' => 'u-bob', 'created_at' => '2026-11-08 10:00:00', 'format' => 'html']);
        };
        self::assertSame(3, $this->json($this->call('PUT', $path, self::ANA, ['content_markdown' => 'two', 'base_revision' => 1]))['revision']);

        // A lock that cannot be taken: nothing written, retry later (1.48: the lock conflict code, REQ-RUNTIME-003 rule 6).
        ApiPageRepository::$lockFails = true;
        $collision                    = $this->call('PUT', $path, self::ANA, ['content_markdown' => 'three', 'base_revision' => 3]);
        $this->assertRefusal($collision, 409, 'CONFLICT_001');
        self::assertSame('CONFLICT_001', $collision->headers->get('X-Conflict-Code'));
        self::assertSame('1', $collision->headers->get('Retry-After'));
        self::assertCount(1, ApiAuditRecorder::$events);

        // A collision that is not a lock conflict (the page row gone under the save) keeps its own code, no conflict header.
        ApiPageRepository::$lockFails  = false;
        ApiPageRepository::$beforeSave = static function (): never {
            throw EntityNotFoundException::fromClassNameAndIdentifier(WikiPage::class, ['gone']);
        };
        $gone = $this->call('PUT', $path, self::ANA, ['content_markdown' => 'four', 'base_revision' => 3]);
        $this->assertRefusal($gone, 409, 'WIKI_SAVE_COLLISION');
        self::assertFalse($gone->headers->has('X-Conflict-Code'));
        self::assertSame('1', $gone->headers->get('Retry-After'));
    }

    /**
     * Audit SH-L1: Doctrine's ORMInvalidArgumentException is an InvalidArgumentException too. In a save or a create it
     * is a server error (logged, `500 SERVER_001`), never read as an archived page or a taken slug; in the icon unit,
     * after the committed write, it is logged and the icon `not_applied`. The business refusals keep their codes.
     */
    public function testAnOrmErrorIsAServerErrorNotABusinessRefusal(): void
    {
        self::assertInstanceOf(InvalidArgumentException::class, new WikiPageArchivedException('x'));
        self::assertInstanceOf(InvalidArgumentException::class, new WikiSlugTakenException('x'));
        $page = $this->page($this->eng, 'Runbook', 'one');
        $path = '/wikis/eng/pages/' . $page->getId();
        $orm  = static fn (): ORMInvalidArgumentException => new ORMInvalidArgumentException('A new entity was found through the relationship \'WikiTrashEntry#page\'.');

        // The business refusals, unchanged.
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'Other', 'slug' => 'runbook']), 409, 'WIKI_003');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'Other', 'slug' => 'Bad Slug']), 400, 'INPUT_002');
        ApiTestHost::$race = static function (WikiPage $target): void {
            self::getContainer()->get('doctrine.dbal.default_connection')->executeStatement('UPDATE wiki_pages SET archived_at = ? WHERE id = ?', ['2026-11-18 10:00:00', $target->getId()]);
        };
        $this->assertRefusal($this->call('PUT', $path, self::ANA, ['content_markdown' => 'two', 'base_revision' => 1]), 409, 'WIKI_PAGE_ARCHIVED');
        ApiTestHost::$race = null;
        self::getContainer()->get('doctrine.dbal.default_connection')->executeStatement('UPDATE wiki_pages SET archived_at = NULL WHERE id = ?', [$page->getId()]);

        // An ORM error in the write: 500, logged; not 409.
        ApiPageRepository::$beforeSave = static fn (): never => throw $orm();
        $this->assertRefusal($this->call('PUT', $path, self::ANA, ['content_markdown' => 'two', 'base_revision' => 1]), 500, 'SERVER_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'Fresh']), 500, 'SERVER_001');

        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);
        self::assertCount(2, array_filter($logger->lines(), static fn (string $line): bool => $line === 'error: Wiki API: unexpected error.'));
        self::assertSame([], ApiAuditRecorder::$events);

        // An ORM error in the icon unit, after the content write committed (QY-L2): the write is answered and audited,
        // the icon is `not_applied`, and the error is logged (not silent).
        ApiPageRepository::$beforeSave = static fn (WikiPage $saved): null => $saved->getIcon() === 'tabler:tool' ? throw $orm() : null;
        $saved                         = $this->call('PUT', $path, self::ANA, ['content_markdown' => 'three', 'base_revision' => 1, 'icon' => 'tabler:tool']);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getContent());
        $body = $this->json($saved);
        self::assertSame(2, $body['revision']);
        self::assertSame([['field' => 'icon', 'reason' => 'not_applied']], $body['warnings']);
        self::assertSame(['page.update'], array_map(static fn ($e): string => $e->operation, ApiAuditRecorder::$events));
        self::assertSame(['content_markdown'], ApiAuditRecorder::$events[0]->changedFields);
        self::assertCount(1, array_filter($logger->lines(), static fn (string $line): bool => $line === 'error: Wiki API: the icon could not be written after the committed write.'));
        self::assertCount(2, array_filter($logger->lines(), static fn (string $line): bool => $line === 'error: Wiki API: unexpected error.'));
    }

    public function testTwoCreatesWithOneSlugAtTheSameInstant(): void
    {
        $this->page($this->eng, 'Runbook', 'x');
        ApiPageRepository::$missSlugs = true;

        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'Runbook']), 409, 'WIKI_003');
        self::assertSame([], ApiAuditRecorder::$events);
    }

    public function testAListenerThatFailsAfterTheCommitLeavesTheWriteAndItsAudit(): void
    {
        $page                        = $this->page($this->eng, 'Runbook', 'one');
        ApiAuditRecorder::$failSaved = true;

        $created = $this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'New'], ['Idempotency-Key' => 'k-fail']);
        $updated = $this->call('PUT', '/wikis/eng/pages/' . $page->getId(), self::ANA, ['content_markdown' => 'two', 'base_revision' => 1]);

        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getContent());
        self::assertSame(['page.create', 'page.update'], array_map(static fn (WikiApiWriteEvent $e): string => $e->operation, ApiAuditRecorder::$events));
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);
        self::assertContains('error: Wiki: a listener failed after the write committed; the write stands.', $logger->lines());
        // The idempotent answer is kept: a retry replays it.
        self::assertSame('true', $this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'New'], ['Idempotency-Key' => 'k-fail'])->headers->get('Idempotency-Replayed'));
    }

    public function testJsonBodiesOnly(): void
    {
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages', self::ANA, 'title=x', ['Content-Type' => 'application/x-www-form-urlencoded']), 415, 'INPUT_005');
        self::assertSame(201, $this->call('POST', '/wikis/eng/pages', self::ANA, ['title' => 'x'], ['Content-Type' => 'application/merge-patch+json; charset=utf-8'])->getStatusCode());
    }

    public function testRestoreAppendsTheOldBody(): void
    {
        $page = $this->page($this->eng, 'Runbook', 'one');
        $path = '/wikis/eng/pages/' . $page->getId();
        $this->call('PUT', $path, self::ANA, ['content_markdown' => 'two', 'base_revision' => 1]);

        $restored = $this->json($this->call('POST', $path . '/revisions/1/restore', self::ANA, ['base_revision' => 2]));
        self::assertSame(3, $restored['revision']);
        self::assertSame('one', $restored['content_markdown']);
        self::assertSame('page.restore', ApiAuditRecorder::$events[1]->operation);

        $this->assertRefusal($this->call('POST', $path . '/revisions/1/restore', self::ANA, ['base_revision' => 2]), 409, 'WIKI_REVISION_CONFLICT');
        $this->assertRefusal($this->call('POST', $path . '/revisions/1/restore', self::ANA, []), 422, 'INPUT_004');
        $this->assertRefusal($this->call('POST', $path . '/revisions/9/restore', self::ANA, ['base_revision' => 3]), 404, 'ACCESS_001');
        $this->token('editor', 'u-ana', WikiApiLevel::Edit);
        $this->assertRefusal($this->call('POST', $path . '/revisions/1/restore', 'editor', ['base_revision' => 3]), 403, 'TOKEN_001');
    }

    public function testMoveWithTheTreesRights(): void
    {
        $a     = $this->page($this->eng, 'A', 'x');
        $b     = $this->page($this->eng, 'B', 'x');
        $child = $this->page($this->eng, 'Child', 'x', $a);

        $moved = $this->json($this->call('POST', '/wikis/eng/pages/' . $child->getId() . '/move', self::ANA, ['parent' => $b->getId(), 'index' => 0]));
        self::assertSame($b->getId(), $moved['parent']);
        self::assertSame('page.move', ApiAuditRecorder::$events[0]->operation);

        $top = $this->json($this->call('POST', '/wikis/eng/pages/' . $child->getId() . '/move', self::ANA, ['parent' => null]));
        self::assertNull($top['parent']);
        // Already there: nothing to audit.
        $this->call('POST', '/wikis/eng/pages/' . $child->getId() . '/move', self::ANA, ['parent' => null, 'index' => 99]);
        self::assertCount(2, ApiAuditRecorder::$events);

        $this->call('POST', '/wikis/eng/pages/' . $b->getId() . '/move', self::ANA, ['parent' => $a->getId()]);
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $a->getId() . '/move', self::ANA, ['parent' => $b->getId()]), 409, 'WIKI_MOVE_001');
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $a->getId() . '/move', self::ANA, ['index' => -1]), 400, 'INPUT_002');
    }

    public function testArchiveOwnPagesAtEditAnyonesAtFull(): void
    {
        $mine   = $this->page($this->eng, 'Mine', 'x');
        $theirs = $this->page($this->eng, 'Theirs', 'x', null, $this->bob);
        $this->token('editor', 'u-ana', WikiApiLevel::Edit);

        $archived = $this->json($this->call('POST', '/wikis/eng/pages/' . $mine->getId() . '/archive', 'editor'));
        self::assertTrue($archived['archived']);
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $theirs->getId() . '/archive', 'editor'), 403, 'TOKEN_001');
        self::assertTrue($this->json($this->call('POST', '/wikis/eng/pages/' . $theirs->getId() . '/archive', self::ANA))['archived']);
        // Again: nothing changes, nothing audited.
        $this->call('POST', '/wikis/eng/pages/' . $theirs->getId() . '/archive', self::ANA);
        self::assertSame(['page.archive', 'page.archive'], array_map(static fn (WikiApiWriteEvent $e): string => $e->operation, ApiAuditRecorder::$events));

        $restored = $this->json($this->call('POST', '/wikis/eng/pages/' . $mine->getId() . '/unarchive', 'editor'));
        self::assertFalse($restored['archived']);
        self::assertSame('page_unarchive', RecordingQuotaListener::$seen[count(RecordingQuotaListener::$seen) - 1]->action);
        RecordingQuotaListener::$denyWith = 'No.';
        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $theirs->getId() . '/unarchive', self::ANA), 403, 'PLAN_002');
    }

    public function testAMoveRacedByTheNewParentLeaving(): void
    {
        $a     = $this->page($this->eng, 'A', 'x');
        $child = $this->page($this->eng, 'Child', 'x');
        // Archived once its Edit right was checked, before the tree's lock.
        ApiTestHost::$race = static function (WikiPage $target) use ($a): bool {
            if ($target->getId() !== $a->getId()) {
                return false;
            }
            self::getContainer()->get('doctrine.dbal.default_connection')->executeStatement('UPDATE wiki_pages SET archived_at = ? WHERE id = ?', ['2026-11-08 10:00:00', $a->getId()]);

            return true;
        };

        $this->assertRefusal($this->call('POST', '/wikis/eng/pages/' . $child->getId() . '/move', self::ANA, ['parent' => $a->getId()]), 404, 'ACCESS_001');
    }

    public function testAnAnswerTheIdempotencyStoreCannotKeepLeavesTheWrite(): void
    {
        $page              = $this->page($this->eng, 'Runbook', 'one');
        ApiTestHost::$race = static function (): void {
            self::getContainer()->get('doctrine.dbal.default_connection')->executeStatement('DROP TABLE wiki_api_idempotency');
        };

        $response = $this->call('PUT', '/wikis/eng/pages/' . $page->getId(), self::ANA, ['content_markdown' => 'two', 'base_revision' => 1], ['Idempotency-Key' => 'k']);

        self::assertSame(200, $response->getStatusCode());
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);
        self::assertContains('error: Wiki API: the idempotency store failed to keep an answer.', $logger->lines());
    }

    public function testAnUploadIsPartOfTheRequestsFingerprint(): void
    {
        $page = $this->page($this->eng, 'Runbook', 'x');
        $file = tempnam(sys_get_temp_dir(), 'wiki-api');
        file_put_contents((string) $file, 'bytes');
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . self::ANA, 'HTTP_IDEMPOTENCY_KEY' => 'k-file'];
        $path   = '/api/wiki/v1/wikis/eng/pages/' . $page->getId() . '/archive';

        $this->client->request('POST', $path, [], ['file' => new UploadedFile((string) $file, 'a.txt', 'text/plain', null, true)], $server);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->client->request('POST', $path, [], [], $server);
        $this->assertRefusal($this->client->getResponse(), 409, 'IDEMP_002');
    }

    public function testTheBodyLimit(): void
    {
        $page = $this->page($this->eng, 'Runbook', 'x');

        $this->assertRefusal($this->call('PUT', '/wikis/eng/pages/' . $page->getId(), self::ANA, ['content_markdown' => str_repeat('x', 1_100_000), 'base_revision' => 1]), 413, 'INPUT_003');
        self::assertSame([], array_column(ApiAuditRecorder::$events, 'operation'));
    }
}
