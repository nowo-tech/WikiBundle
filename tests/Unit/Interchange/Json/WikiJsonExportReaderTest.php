<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Interchange\Json;

use Nowo\WikiBundle\Interchange\Json\WikiJsonExportReader;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Interchange\WikiInterchangeException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function array_keys;
use function chmod;
use function file_put_contents;
use function ini_get;
use function ini_set;
use function json_encode;
use function max;
use function memory_get_usage;
use function mkdir;
use function str_repeat;
use function strlen;
use function symlink;
use function sys_get_temp_dir;
use function uniqid;

use const JSON_THROW_ON_ERROR;

final class WikiJsonExportReaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/wiki-json-reader-' . uniqid('', true);
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        @chmod($this->dir . '/Locked.json', 0o600);
        (new Filesystem())->remove($this->dir);
    }

    public function testReadsDocumentsAndAttachmentsAndReportsWhatItCannotUse(): void
    {
        file_put_contents($this->dir . '/METADATA.json', '{"exportVersion": 1}');
        $this->json('A.json', [
            'collection' => ['name' => 'A'],
            'documents'  => [
                'd1'   => ['id' => 'd1', 'urlId' => 'AbCdEf1234', 'title' => "  Intro\x07 ", 'data' => ['type' => 'doc', 'content' => []], 'parentDocumentId' => null],
                'd2'   => ['title' => '', 'urlId' => 'bad url', 'data' => [1, 2], 'parentDocumentId' => 'd1'],
                'bad'  => 'not a document',
                ''     => ['id' => '../x'],
                'dup'  => ['id' => 'd1'],
                'long' => ['id' => 'l', 'title' => str_repeat('é', 300)],
            ],
            'attachments' => [
                'a1'    => ['id' => 'a1', 'name' => 'logo.png', 'key' => 'uploads/u/a1/logo.png'],
                'a2'    => ['key' => 'uploads/u/a2/x.png'],
                'nokey' => ['id' => 'nokey'],
                'junk'  => 'x',
            ],
        ]);
        $this->json('B.json', ['documents' => ['b1' => ['id' => 'b1', 'title' => 'B']], 'attachments' => 'none']);
        $this->json('Other.json', ['something' => 'else']);
        file_put_contents($this->dir . '/Broken.json', '{');
        file_put_contents($this->dir . '/notes.txt', 'ignored');
        mkdir($this->dir . '/dir.json');

        $export = $this->reader()->read($this->dir);

        self::assertSame(['d1', 'd2', 'l', 'b1'], array_keys($export->documents));
        self::assertSame('AbCdEf1234', $export->documents['d1']->urlId);
        self::assertSame('Intro', $export->documents['d1']->title);
        self::assertSame(['type' => 'doc', 'content' => []], $export->documents['d1']->data);
        self::assertSame('A.json', $export->documents['d1']->source);
        self::assertNull($export->documents['d2']->urlId);
        self::assertSame('Untitled', $export->documents['d2']->title);
        self::assertSame([], $export->documents['d2']->data);
        self::assertSame('d1', $export->documents['d2']->parentId);
        self::assertSame(255, mb_strlen($export->documents['l']->title));
        self::assertSame(['a1', 'a2'], array_keys($export->attachments));
        self::assertSame('file', $export->attachments['a2']->name);
        self::assertSame([
            'A.json: 2 document(s) without a valid id skipped.',
            'A.json: 1 document(s) with an id already read skipped.',
            'Broken.json: not valid JSON (or nested deeper than 512 levels).',
            'Other.json: not a collection of the export, skipped.',
        ], $export->failures);
        self::assertSame(5, $export->failed);
        self::assertTrue($this->reader()->isJsonExport($this->dir));
    }

    public function testCapsTheDocumentsAndAttachments(): void
    {
        file_put_contents($this->dir . '/metadata.json', '{}');
        $this->json('A.json', [
            'documents'   => ['a' => ['id' => 'a'], 'b' => ['id' => 'b'], 'c' => ['id' => 'c']],
            'attachments' => ['x' => ['key' => 'uploads/x'], 'y' => ['key' => 'uploads/y'], 'z' => ['key' => 'uploads/z']],
        ]);

        $export = (new WikiJsonExportReader(new WikiArchiveHelper(), 2))->read($this->dir);

        self::assertSame(['a', 'b'], array_keys($export->documents));
        self::assertSame(['x', 'y'], array_keys($export->attachments));
        self::assertSame(['A.json: more than 2 documents, the rest was not read.', 'A.json: more than 2 attachments, the rest was not read.'], $export->failures);
    }

    public function testRefusesWhatIsNotAnExport(): void
    {
        self::assertFalse($this->reader()->isJsonExport($this->dir . '/missing'));
        self::assertFalse($this->reader()->isJsonExport($this->dir));

        try {
            $this->reader()->read($this->dir);
            self::fail('metadata.json is required');
        } catch (WikiInterchangeException $exception) {
            self::assertSame('Not a JSON outline export: metadata.json is missing.', $exception->getMessage());
        }

        file_put_contents($this->dir . '/metadata.json', '"a string"');
        self::assertFalse($this->reader()->isJsonExport($this->dir), 'metadata.json alone');

        try {
            $this->reader()->read($this->dir);
            self::fail('metadata.json must be an object');
        } catch (WikiInterchangeException $exception) {
            self::assertSame('Not a JSON outline export: metadata.json is not a JSON object.', $exception->getMessage());
        }

        file_put_contents($this->dir . '/metadata.json', '{}');
        file_put_contents($this->dir . '/Big.json', str_repeat(' ', 2048));
        $this->expectException(WikiInterchangeException::class);
        $this->expectExceptionMessage('JSON file "Big.json" exceeds the limit of 1024 bytes.');
        (new WikiJsonExportReader(new WikiArchiveHelper(maxJsonBytes: 1024)))->read($this->dir);
    }

    /**
     * Audit ZKU-L-1: dense JSON (small objects decode at over 50 bytes per byte) is refused before it is decoded. In its
     * own process: a long run (coverage) holds freed chunks, so the real heap can sit far above memory_get_usage().
     */
    #[RunInSeparateProcess]
    public function testDenseJsonThatWouldNotFitInMemoryIsRefusedCleanly(): void
    {
        file_put_contents($this->dir . '/metadata.json', '{}');
        // About 4 MiB of {"a":1}: under the JSON file limit and under 10 times the free memory, but about 200 MiB decoded.
        $dense = '{"documents": {}, "x": [' . str_repeat('{"a":1},', 524288) . '{"a":1}]}';
        file_put_contents($this->dir . '/Dense.json', $dense);
        self::assertGreaterThan(64 * strlen($dense), WikiArchiveHelper::estimateDecodedBytes($dense));

        $limit = ini_get('memory_limit');
        // PHP refuses a limit under the memory it holds (a long run keeps freed chunks): never below that.
        ini_set('memory_limit', (string) max(memory_get_usage() + 10 * strlen($dense) + 16777216, memory_get_usage(true) + 1048576));

        try {
            $this->reader()->read($this->dir);
            self::fail('Expected the dense JSON to be refused.');
        } catch (WikiInterchangeException $exception) {
            self::assertStringContainsString('more than the memory limit of this server allows', $exception->getMessage());
        } finally {
            ini_set('memory_limit', $limit);
        }

        ini_set('memory_limit', '-1');

        try {
            self::assertSame([], $this->reader()->read($this->dir)->documents, 'no memory limit: nothing to check');
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /** Audit ZKU-v-4: millions of invalid items cost one message per file and reason, not one each. */
    public function testMillionsOfInvalidItemsAreOneMessage(): void
    {
        file_put_contents($this->dir . '/metadata.json', '{}');
        file_put_contents($this->dir . '/Ones.json', '{"documents": [' . str_repeat('1,', 5999999) . '1]}');

        $limit = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage() + 314572800));

        try {
            $this->reader()->read($this->dir);
            self::fail('Expected the export to be refused before it is decoded.');
        } catch (WikiInterchangeException $exception) {
            self::assertStringContainsString('more than the memory limit of this server allows', $exception->getMessage());
        } finally {
            ini_set('memory_limit', $limit);
        }

        ini_set('memory_limit', '-1');

        try {
            $export = $this->reader()->read($this->dir);
        } finally {
            ini_set('memory_limit', $limit);
        }
        self::assertSame(['Ones.json: 6000000 document(s) without a valid id skipped.'], $export->failures);
        self::assertSame(6000000, $export->failed);
    }

    public function testAnUnreadableCollectionIsAFailure(): void
    {
        file_put_contents($this->dir . '/metadata.json', '{}');
        file_put_contents($this->dir . '/Locked.json', '{"documents": {}}');
        chmod($this->dir . '/Locked.json', 0o000);
        if (is_readable($this->dir . '/Locked.json')) {
            self::markTestSkipped('Running as root: permissions are not enforced.');
        }

        self::assertSame(['Locked.json: cannot be read.'], $this->reader()->read($this->dir)->failures);
    }

    public function testResolvesOnlyFilesUnderUploads(): void
    {
        mkdir($this->dir . '/uploads/u', 0o700, true);
        file_put_contents($this->dir . '/uploads/u/a.png', 'x');
        file_put_contents($this->dir . '/secret.txt', 's');
        symlink($this->dir . '/secret.txt', $this->dir . '/uploads/u/link.png');
        mkdir($this->dir . '/uploads/u/dir.png');
        $outside = sys_get_temp_dir() . '/wiki-json-outside-' . uniqid('', true);
        mkdir($outside);
        file_put_contents($outside . '/o.png', 'o');
        symlink($outside, $this->dir . '/uploads/escape');

        $reader = $this->reader();

        try {
            self::assertNotNull($reader->resolveFile($this->dir, 'uploads/u/a.png'));
            self::assertNotNull($reader->resolveFile($this->dir, 'uploads\\u\\a.png'));
            foreach ([
                'secret.txt', 'uploads/../secret.txt', 'uploads/./u/a.png', "uploads/u/a.png\0", '/etc/passwd', 'uploads/u/missing.png',
                'uploads/u/link.png', 'uploads/u/dir.png', 'uploads/escape/o.png',
            ] as $key) {
                self::assertNull($reader->resolveFile($this->dir, $key), $key);
            }
            self::assertNull($reader->resolveFile($this->dir . '/missing', 'uploads/u/a.png'));
        } finally {
            (new Filesystem())->remove($outside);
        }
    }

    private function reader(): WikiJsonExportReader
    {
        return new WikiJsonExportReader(new WikiArchiveHelper());
    }

    /**
     * @param array<mixed> $data
     */
    private function json(string $name, array $data): void
    {
        file_put_contents($this->dir . '/' . $name, json_encode($data, JSON_THROW_ON_ERROR));
    }
}
