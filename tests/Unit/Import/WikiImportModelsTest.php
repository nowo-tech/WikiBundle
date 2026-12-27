<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Import;

use Closure;
use DateTimeImmutable;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Import\DenyingWikiImportPolicy;
use Nowo\WikiBundle\Import\Model\WikiImportAuthor;
use Nowo\WikiBundle\Import\Model\WikiImportFile;
use Nowo\WikiBundle\Import\Model\WikiImportPage;
use Nowo\WikiBundle\Import\Model\WikiImportReport;
use Nowo\WikiBundle\Import\Model\WikiImportSession;
use Nowo\WikiBundle\Import\Model\WikiImportStart;
use Nowo\WikiBundle\Import\WikiImportException;
use Nowo\WikiBundle\Import\WikiImportRules;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use Nowo\WikiBundle\ValueObject\WikiUserRef;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function str_repeat;

use const NAN;

/**
 * 2.15 (Beacon spec 325): the input rules of the import port's value objects, its refusal and the denying policy.
 */
final class WikiImportModelsTest extends TestCase
{
    public function testStartRules(): void
    {
        $start = new WikiImportStart('space', 'clickup', new WikiUserRef('App\\User', '7'), 'run:2026-12.a', "  ClickUp\nimport  ");
        self::assertSame('ClickUp import', $start->label);
        self::assertSame('run:2026-12.a', $start->sessionKey);
        self::assertNull((new WikiImportStart('space', 'other_wiki'))->label);

        $this->assertRefused(WikiImportException::INVALID_SOURCE, static fn (): WikiImportStart => new WikiImportStart('space', 'ClickUp'));
        $this->assertRefused(WikiImportException::INVALID_SOURCE, static fn (): WikiImportStart => new WikiImportStart('space', str_repeat('a', 33)));
        $this->assertRefused(WikiImportException::INVALID_SESSION, static fn (): WikiImportStart => new WikiImportStart('space', 'clickup', null, '-run'));
        $this->assertRefused(WikiImportException::INVALID_SESSION, static fn (): WikiImportStart => new WikiImportStart('space', 'clickup', null, str_repeat('a', 65)));
    }

    public function testSessionRules(): void
    {
        // Audit ZQS-L7: a session a host builds or changes itself is held to the rules of WikiImportStart.
        $session = new WikiImportSession('run-1', 'space', 'clickup', null, 'ClickUp import');
        self::assertSame('ClickUp import', $session->label);
        $this->assertRefused(WikiImportException::INVALID_SOURCE, static fn (): WikiImportSession => new WikiImportSession('run-1', 'space', 'Click Up'));
        $this->assertRefused(WikiImportException::INVALID_SESSION, static fn (): WikiImportSession => new WikiImportSession('', 'space', 'clickup'));
        $this->assertRefused(WikiImportException::INVALID_SESSION, static fn (): WikiImportSession => new WikiImportSession(str_repeat('a', 65), 'space', 'clickup'));
        $this->assertRefused(WikiImportException::INVALID_NAME, static fn (): WikiImportSession => new WikiImportSession('run-1', 'space', 'clickup', null, "Two\nlines"));
        $this->assertRefused(WikiImportException::INVALID_NAME, static fn (): WikiImportSession => new WikiImportSession('run-1', 'space', 'clickup', null, str_repeat('a', 121)));
    }

    public function testAuthorRules(): void
    {
        $user = WikiImportAuthor::user(new WikiUserRef('App\\User', '7'));
        self::assertFalse($user->isGuest());
        $guest = WikiImportAuthor::guest('u-1', " Ana\tPérez ");
        self::assertTrue($guest->isGuest());
        self::assertSame('Ana Pérez', $guest->guestDisplayName);
        self::assertSame('u-1', $guest->guestExternalId);

        $this->assertRefused(WikiImportException::INVALID_EXTERNAL_ID, static fn (): WikiImportAuthor => WikiImportAuthor::guest('', 'Ana'));
        $this->assertRefused(WikiImportException::INVALID_NAME, static fn (): WikiImportAuthor => WikiImportAuthor::guest('u-1', " \u{200B} "));
    }

    public function testPageRules(): void
    {
        $page = new WikiImportPage('doc-1', "  Road\nmap ", 'x', 'parent', 2, null, null, null, ['archived', 'x'], ['url' => 'u', 'n' => null]);
        self::assertSame('Road map', $page->title);
        self::assertTrue($page->has(WikiImportPage::FLAG_ARCHIVED));
        self::assertFalse($page->has('pinned'));
        self::assertSame('{}', WikiImportPage::encodeMeta([]));

        foreach (['', ' doc', 'doc ', "do\u{0}c", "do\u{200E}c", str_repeat('a', 192), "\xC3\x28"] as $bad) {
            $this->assertRefused(WikiImportException::INVALID_EXTERNAL_ID, static fn (): WikiImportPage => new WikiImportPage($bad, 'T', 'x'));
        }
        self::assertTrue(WikiImportRules::isExternalId(str_repeat('a', 191)));
        $this->assertRefused(WikiImportException::INVALID_EXTERNAL_ID, static fn (): WikiImportPage => new WikiImportPage('doc', 'T', 'x', ' p'));
        $this->assertRefused(WikiImportException::INVALID_PLACEMENT, static fn (): WikiImportPage => new WikiImportPage('doc', 'T', 'x', null, -1));
        $this->assertRefused(WikiImportException::INVALID_PLACEMENT, static fn (): WikiImportPage => new WikiImportPage('doc', 'T', 'x', 'doc'));
        $this->assertRefused(WikiImportException::INVALID_TIMESTAMP, static fn (): WikiImportPage => new WikiImportPage('doc', 'T', 'x', null, 0, new DateTimeImmutable('2024-02-02'), new DateTimeImmutable('2024-02-01')));
        $this->assertRefused(WikiImportException::INVALID_META, static fn (): WikiImportPage => new WikiImportPage('doc', 'T', 'x', meta: [1 => 'x']));
        $this->assertRefused(WikiImportException::INVALID_META, static fn (): WikiImportPage => new WikiImportPage('doc', 'T', 'x', meta: ['a' => ['nested']]));
        $this->assertRefused(WikiImportException::INVALID_META, static fn (): WikiImportPage => new WikiImportPage('doc', 'T', 'x', meta: ['a' => str_repeat('b', 4096)]));
        $this->assertRefused(WikiImportException::INVALID_META, static fn (): WikiImportPage => new WikiImportPage('doc', 'T', 'x', meta: ['a' => NAN]));
        $this->assertRefused(WikiImportException::INVALID_TITLE, static fn (): WikiImportPage => new WikiImportPage('doc', " \n ", 'x'));
    }

    public function testFileRules(): void
    {
        $file = new WikiImportFile('f-1', 'doc-1', '/tmp/x', 'x.txt');
        self::assertSame('doc-1', $file->pageExternalId);
        $this->assertRefused(WikiImportException::INVALID_EXTERNAL_ID, static fn (): WikiImportFile => new WikiImportFile('', 'doc-1', '/tmp/x', 'x.txt'));
        $this->assertRefused(WikiImportException::INVALID_EXTERNAL_ID, static fn (): WikiImportFile => new WikiImportFile('f-1', '', '/tmp/x', 'x.txt'));
    }

    public function testTimestampsPlausibility(): void
    {
        $now = new DateTimeImmutable('2026-01-01 00:00:00');
        self::assertTrue(WikiImportRules::isPlausible($now->modify('+299 seconds'), $now));
        self::assertFalse(WikiImportRules::isPlausible($now->modify('+301 seconds'), $now));
        self::assertFalse(WikiImportRules::isPlausible(new DateTimeImmutable('1969-12-31'), $now));
    }

    public function testExceptionDetailsAndReport(): void
    {
        $cause    = new RuntimeException('lock');
        $conflict = new WikiImportException(WikiImportException::CONFLICT, 3, $cause);
        self::assertSame('Wiki import refused: conflict (CONFLICT_001)', $conflict->getMessage());
        self::assertSame(['reason' => 'conflict', 'retryAfterSeconds' => 3], $conflict->details());
        self::assertSame($cause, $conflict->getPrevious());
        self::assertSame(['reason' => 'import_forbidden'], (new WikiImportException(WikiImportException::IMPORT_FORBIDDEN))->details());
        self::assertSame('Wiki import refused: file_rejected (scanner_rejected)', (new WikiImportException(WikiImportException::FILE_REJECTED, null, null, 'scanner_rejected'))->getMessage());

        $report = new WikiImportReport('s', 'space', 'clickup', ['created' => 2]);
        self::assertSame(2, $report->count('created'));
        self::assertSame(0, $report->count('updated'));
        self::assertSame([], $report->issues);
    }

    public function testTheDefaultPolicyDeniesEveryone(): void
    {
        $space = new WikiSpaceSnapshot('id', 'docs', 'Docs', WikiSpaceOwnerScope::Team, 'team-1', new DateTimeImmutable(), new DateTimeImmutable());
        self::assertFalse((new DenyingWikiImportPolicy())->mayImport(new WikiUserRef('App\\User', '1'), $space, 'clickup'));
        self::assertFalse((new DenyingWikiImportPolicy())->mayImport(null, $space, 'clickup'));
    }

    private function assertRefused(string $reason, Closure $make): void
    {
        try {
            $make();
            self::fail('Expected the refusal ' . $reason . '.');
        } catch (WikiImportException $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }
}
