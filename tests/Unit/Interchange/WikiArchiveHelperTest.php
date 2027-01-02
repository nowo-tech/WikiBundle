<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Interchange;

use InvalidArgumentException;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Interchange\WikiInterchangeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use ZipArchive;

use function count;
use function dirname;
use function ini_get;
use function sprintf;
use function strlen;

use const FILE_APPEND;
use const PHP_BINARY;

final class WikiArchiveHelperTest extends TestCase
{
    private WikiArchiveHelper $helper;

    protected function setUp(): void
    {
        $this->helper = new WikiArchiveHelper();
    }

    public function testIsZipPath(): void
    {
        $zip = sys_get_temp_dir() . '/wiki-archive-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($zip, '');

        try {
            self::assertTrue($this->helper->isZipPath($zip));
            self::assertFalse($this->helper->isZipPath(__FILE__));
        } finally {
            unlink($zip);
        }
    }

    public function testExtractZipCreatesDirectoryWithMarkdown(): void
    {
        $sourceDir = sys_get_temp_dir() . '/wiki-archive-src-' . bin2hex(random_bytes(4));
        mkdir($sourceDir);
        file_put_contents($sourceDir . '/page.md', '# Page');

        $zipPath = sys_get_temp_dir() . '/wiki-archive-' . bin2hex(random_bytes(4)) . '.zip';
        $zip     = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFile($sourceDir . '/page.md', 'page.md');
        $zip->close();

        try {
            $extracted = $this->helper->extractZip($zipPath);

            self::assertDirectoryExists($extracted);
            self::assertFileExists($extracted . '/page.md');
            $this->helper->removeDirectory($extracted);
        } finally {
            unlink($sourceDir . '/page.md');
            rmdir($sourceDir);
            unlink($zipPath);
        }
    }

    public function testExtractZipThrowsWhenFileMissing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->helper->extractZip('/tmp/missing-' . bin2hex(random_bytes(4)) . '.zip');
    }

    public function testCreateZipFromDirectory(): void
    {
        $sourceDir = sys_get_temp_dir() . '/wiki-archive-src-' . bin2hex(random_bytes(4));
        mkdir($sourceDir);
        file_put_contents($sourceDir . '/intro.md', '# Intro');

        $zipPath = sys_get_temp_dir() . '/wiki-archive-' . bin2hex(random_bytes(4)) . '.zip';

        try {
            $this->helper->createZipFromDirectory($sourceDir, $zipPath);

            self::assertFileExists($zipPath);
            self::assertSame(0o600, fileperms($zipPath) & 0o777, 'exported spaces are owner-only');
            $zip = new ZipArchive();
            $zip->open($zipPath);
            self::assertNotFalse($zip->locateName('intro.md'));
            $zip->close();
        } finally {
            unlink($sourceDir . '/intro.md');
            rmdir($sourceDir);
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
        }
    }

    public function testCreateZipThrowsWhenDirectoryMissing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->helper->createZipFromDirectory('/tmp/missing-' . bin2hex(random_bytes(4)), '/tmp/out.zip');
    }

    /**
     * 2.17.0: a file that cannot be added is a failed archive, not one without that file; nothing of it is left behind,
     * and an older archive at the target stays as it was.
     */
    public function testAFileThatCannotBeAddedLeavesNoArchive(): void
    {
        $base   = sys_get_temp_dir() . '/wiki-zip-fail-' . bin2hex(random_bytes(4));
        $source = $base . '/source';
        mkdir($source, 0700, true);
        file_put_contents($source . '/a.md', 'a');
        symlink($base . '/gone', $source . '/broken.md');
        file_put_contents($source . '/z.md', 'z');

        try {
            foreach ([$base . '/new.zip' => null, $base . '/older.zip' => 'older archive'] as $target => $older) {
                if ($older !== null) {
                    file_put_contents($target, $older);
                }
                try {
                    $this->helper->createZipFromDirectory($source, $target);
                    self::fail('The archive misses a file.');
                } catch (RuntimeException $exception) {
                    self::assertSame('Unable to add a file to the ZIP archive.', $exception->getMessage());
                }
                clearstatcache();
                self::assertSame($older, is_file($target) ? file_get_contents($target) : null);
            }
            self::assertSame(['older.zip', 'source'], array_values(array_diff(scandir($base) ?: [], ['.', '..'])));

            // The same helper writes the next archive (worker mode), over the older one.
            unlink($source . '/broken.md');
            $this->helper->createZipFromDirectory($source, $base . '/older.zip');
            $zip = new ZipArchive();
            self::assertTrue($zip->open($base . '/older.zip'));
            self::assertSame(['a', 'z'], [$zip->getFromName('a.md'), $zip->getFromName('z.md')]);
            $zip->close();
            self::assertSame(0o600, fileperms($base . '/older.zip') & 0o777);
        } finally {
            @unlink($source . '/broken.md');
            $this->helper->removeDirectory($base);
        }
    }

    /** 2.17.0: the archive is not written over its target until it is complete, also when only the close fails. */
    public function testAnEmptySourceKeepsTheOlderArchive(): void
    {
        $base = sys_get_temp_dir() . '/wiki-zip-empty-' . bin2hex(random_bytes(4));
        mkdir($base . '/source', 0700, true);
        file_put_contents($base . '/older.zip', 'older archive');

        try {
            $this->helper->createZipFromDirectory($base . '/source', $base . '/older.zip');
            self::fail('There is nothing to archive.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('was not written', $exception->getMessage());
            self::assertSame('older archive', file_get_contents($base . '/older.zip'));
        } finally {
            $this->helper->removeDirectory($base);
        }
    }

    /** 2.17.0: an archive that cannot be written, or cannot take its place, is a failure without leftovers. */
    public function testATargetThatCannotBeWrittenIsAFailure(): void
    {
        $base = sys_get_temp_dir() . '/wiki-zip-target-' . bin2hex(random_bytes(4));
        mkdir($base . '/source', 0700, true);
        file_put_contents($base . '/source/a.md', 'a');

        try {
            foreach (['/missing/out.zip', '/source/a.md/out.zip', '/' . str_repeat('x', 300) . '.zip'] as $target) {
                try {
                    $this->helper->createZipFromDirectory($base . '/source', $base . $target);
                    self::fail('The target cannot be written.');
                } catch (RuntimeException) {
                    self::assertSame(['source'], array_values(array_diff(scandir($base) ?: [], ['.', '..'])));
                }
            }
        } finally {
            $this->helper->removeDirectory($base);
        }
    }

    /**
     * 2.17.0: with an open umask, nothing of an archive can be read by somebody else while it is written, nor when its
     * process is killed. Its own PHP process, looked at from here.
     */
    public function testAnArchiveIsPrivateWhileItIsWrittenAndAfterAKill(): void
    {
        $base = sys_get_temp_dir() . '/wiki-zip-private-' . bin2hex(random_bytes(4));
        mkdir($base . '/out', 0755, true);
        chmod($base, 0755);
        chmod($base . '/out', 0755);
        mkdir($base . '/source', 0700);
        $chunk = random_bytes(1024 * 1024);
        for ($i = 0; $i < 80; ++$i) {
            file_put_contents($base . '/source/page.md', $chunk, FILE_APPEND);
        }
        file_put_contents($base . '/run.php', sprintf('<?php umask(022); require %s; (new %s())->createZipFromDirectory(%s, %s);', var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true), WikiArchiveHelper::class, var_export($base . '/source', true), var_export($base . '/out/wiki.zip', true)));

        try {
            $process = proc_open([PHP_BINARY, $base . '/run.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            self::assertIsResource($process);
            $written  = 0;
            $deadline = microtime(true) + 60;
            while ($written < 1024 * 1024 && microtime(true) < $deadline) {
                clearstatcache();
                $written = 0;
                foreach (self::openToOthers($base . '/out') as $path => $open) {
                    self::assertFalse($open, $path . ' can be read by others.');
                    $written += is_file($path) ? (int) @filesize($path) : 0;
                }
                usleep(500);
            }
            proc_terminate($process, 9);
            proc_close($process);
            self::assertGreaterThan(0, $written, 'The archive was seen half-written.');

            $left = array_values(array_diff(scandir($base . '/out') ?: [], ['.', '..']));
            self::assertCount(1, $left, 'A killed process removes nothing.');
            self::assertMatchesRegularExpression('/^wiki-archive-[0-9a-f]{16}\.part$/D', $left[0]);
            self::assertSame(0o700, fileperms($base . '/out/' . $left[0]) & 0o777);
            foreach (self::openToOthers($base . '/out') as $path => $open) {
                self::assertFalse($open, $path . ' can be read by others.');
            }

            // The next export beside it removes it once it is old, and nothing else.
            file_put_contents($base . '/source/page.md', 'small');
            mkdir($base . '/out/wiki-archive-mine.part');
            symlink($base . '/source', $base . '/out/wiki-archive-0123456789abcdef.part');
            file_put_contents($base . '/out/wiki-export-docs-20261231.zip', 'mine');
            touch($base . '/out/wiki-archive-mine.part', time() - 3700);
            touch($base . '/out/wiki-export-docs-20261231.zip', time() - 3700);
            $this->helper->createZipFromDirectory($base . '/source', $base . '/out/wiki.zip');
            self::assertDirectoryExists($base . '/out/' . $left[0], 'A recent one may be a live export.');
            touch($base . '/out/' . $left[0], time() - 3700);
            clearstatcache();
            $this->helper->createZipFromDirectory($base . '/source', $base . '/out/wiki.zip');
            self::assertSame(['wiki-archive-0123456789abcdef.part', 'wiki-archive-mine.part', 'wiki-export-docs-20261231.zip', 'wiki.zip'], array_values(array_diff(scandir($base . '/out') ?: [], ['.', '..'])));
            self::assertFileExists($base . '/source/page.md');
            self::assertSame(0o600, fileperms($base . '/out/wiki.zip') & 0o777);
        } finally {
            if (is_link($base . '/out/wiki-archive-0123456789abcdef.part')) {
                unlink($base . '/out/wiki-archive-0123456789abcdef.part');
            }
            $this->helper->removeDirectory($base);
        }
    }

    /**
     * Every path under a directory, and whether another user can read it: its mode lets them, and so do the directories
     * above it.
     *
     * @return array<string, bool>
     */
    private static function openToOthers(string $directory): array
    {
        $open = [];
        foreach (@scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            $mode = @fileperms($path);
            if ($mode === false) {
                continue;
            }
            $others      = ($mode & 0o077) !== 0;
            $open[$path] = $others;
            if (is_dir($path) && !is_link($path)) {
                foreach (self::openToOthers($path) as $inner => $innerOpen) {
                    $open[$inner] = $others && $innerOpen;
                }
            }
        }

        return $open;
    }

    /** 2.17.0: an archive written into its own source holds the pages only. */
    public function testAnArchiveInItsOwnSourceDoesNotHoldItself(): void
    {
        $base = sys_get_temp_dir() . '/wiki-zip-inside-' . bin2hex(random_bytes(4));
        mkdir($base . '/sub', 0700, true);
        file_put_contents($base . '/sub/a.md', 'a');

        try {
            $this->helper->createZipFromDirectory($base, $base . '/out.zip');
            $zip = new ZipArchive();
            self::assertTrue($zip->open($base . '/out.zip'));
            $names = [];
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $names[] = $zip->getNameIndex($i);
            }
            $zip->close();
            sort($names);
            self::assertSame(['sub/', 'sub/a.md'], $names);
        } finally {
            $this->helper->removeDirectory($base);
        }
    }

    /** A target that is a link stays one: the file it stands for is written, also when that does not exist yet. */
    public function testATargetThatIsALinkIsFollowed(): void
    {
        $base = sys_get_temp_dir() . '/wiki-zip-link-' . bin2hex(random_bytes(4));
        mkdir($base . '/source', 0700, true);
        mkdir($base . '/disk');
        mkdir($base . '/links');
        file_put_contents($base . '/source/a.md', 'a');
        file_put_contents($base . '/disk/older.zip', 'older archive');
        $links = [
            'latest.zip'   => [$base . '/disk/older.zip', 'older.zip'],
            'dangling.zip' => [$base . '/disk/new.zip', 'new.zip'],
            'relative.zip' => ['../disk/relative.zip', 'relative.zip'],
            'chain.zip'    => ['second', 'end.zip'],
            'second'       => [$base . '/disk/end.zip', null],
            'nowhere.zip'  => [$base . '/missing/x.zip', false],
            'loop.zip'     => ['loop.zip', false],
        ];

        try {
            foreach ($links as $link => [$to]) {
                symlink($to, $base . '/links/' . $link);
            }
            foreach ($links as $link => [$to, $file]) {
                if ($file === null) {
                    continue;
                }
                try {
                    $this->helper->createZipFromDirectory($base . '/source', $base . '/links/' . $link);
                    self::assertIsString($file, $link . ' leads nowhere.');
                    $zip = new ZipArchive();
                    self::assertTrue($zip->open($base . '/disk/' . $file));
                    self::assertSame('a', $zip->getFromName('a.md'));
                    $zip->close();
                } catch (RuntimeException $exception) {
                    self::assertFalse($file, $link . ': ' . $exception->getMessage());
                }
                self::assertSame($to, readlink($base . '/links/' . $link));
            }
            self::assertSame(['end.zip', 'new.zip', 'older.zip', 'relative.zip'], array_values(array_diff(scandir($base . '/disk') ?: [], ['.', '..'])));
        } finally {
            foreach (array_keys($links) as $link) {
                @unlink($base . '/links/' . $link);
            }
            $this->helper->removeDirectory($base);
        }
    }

    /** 2.17.0: a failed archive is not written first, on a disk that may be full. */
    public function testAFailedArchiveIsNotWritten(): void
    {
        if (!is_readable('/proc/self/io')) {
            self::markTestSkipped('Needs /proc/self/io.');
        }
        $base = sys_get_temp_dir() . '/wiki-zip-io-' . bin2hex(random_bytes(4));
        mkdir($base . '/source/sub', 0700, true);
        file_put_contents($base . '/source/page.md', random_bytes(4 * 1024 * 1024));
        // In a folder: read after the page whatever the order of the directory (the page is added or not reached at all).
        symlink($base . '/gone', $base . '/source/sub/broken.md');
        $written = static fn (): int => preg_match('/^wchar: (\d+)$/m', (string) file_get_contents('/proc/self/io'), $match) === 1 ? (int) $match[1] : 0;

        try {
            $before = $written();
            try {
                $this->helper->createZipFromDirectory($base . '/source', $base . '/out.zip');
                self::fail('The archive misses a file.');
            } catch (RuntimeException) {
            }
            self::assertLessThan(1024 * 1024, $written() - $before);
        } finally {
            unlink($base . '/source/sub/broken.md');
            $this->helper->removeDirectory($base);
        }
    }

    public function testRemoveDirectoryDeletesTree(): void
    {
        $root = sys_get_temp_dir() . '/wiki-archive-rm-' . bin2hex(random_bytes(4));
        mkdir($root);
        mkdir($root . '/nested');
        file_put_contents($root . '/nested/file.txt', 'x');

        $this->helper->removeDirectory($root);

        self::assertDirectoryDoesNotExist($root);
    }

    public function testRemoveDirectoryIgnoresMissingPath(): void
    {
        $this->helper->removeDirectory('/tmp/missing-' . bin2hex(random_bytes(4)));
        self::assertTrue(true);
    }

    public function testExtractZipThrowsWhenArchiveCannotOpen(): void
    {
        $zipPath = sys_get_temp_dir() . '/wiki-archive-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($zipPath, 'not-a-zip');

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->helper->extractZip($zipPath);
        } finally {
            unlink($zipPath);
        }
    }

    public function testCreateZipAddsSubdirectories(): void
    {
        $sourceDir = sys_get_temp_dir() . '/wiki-archive-src-' . bin2hex(random_bytes(4));
        $nestedDir = $sourceDir . '/nested';
        mkdir($nestedDir, 0777, true);
        file_put_contents($nestedDir . '/intro.md', '# Intro');

        $zipPath = sys_get_temp_dir() . '/wiki-archive-' . bin2hex(random_bytes(4)) . '.zip';

        try {
            $this->helper->createZipFromDirectory($sourceDir, $zipPath);

            $zip = new ZipArchive();
            $zip->open($zipPath);
            self::assertNotFalse($zip->locateName('nested/intro.md'));
            $zip->close();
        } finally {
            unlink($nestedDir . '/intro.md');
            rmdir($nestedDir);
            rmdir($sourceDir);
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
        }
    }

    public function testCreateZipAddsEmptySubdirectory(): void
    {
        $sourceDir = sys_get_temp_dir() . '/wiki-archive-src-' . bin2hex(random_bytes(4));
        $nestedDir = $sourceDir . '/nested';
        mkdir($nestedDir, 0777, true);

        $zipPath = sys_get_temp_dir() . '/wiki-archive-' . bin2hex(random_bytes(4)) . '.zip';

        try {
            $this->helper->createZipFromDirectory($sourceDir, $zipPath);

            $zip = new ZipArchive();
            $zip->open($zipPath);
            self::assertNotFalse($zip->locateName('nested/'));
            $zip->close();
        } finally {
            rmdir($nestedDir);
            rmdir($sourceDir);
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
        }
    }

    public function testCreateZipThrowsWhenZipPathIsDirectory(): void
    {
        $sourceDir = sys_get_temp_dir() . '/wiki-archive-src-' . bin2hex(random_bytes(4));
        mkdir($sourceDir);
        file_put_contents($sourceDir . '/intro.md', '# Intro');

        try {
            $this->expectException(RuntimeException::class);
            $this->helper->createZipFromDirectory($sourceDir, $sourceDir);
        } finally {
            unlink($sourceDir . '/intro.md');
            rmdir($sourceDir);
        }
    }

    public function testCreateZipThrowsWhenNothingWasWritten(): void
    {
        // ZipArchive writes no file for an archive without entries: callers must not get a missing path back.
        $sourceDir = sys_get_temp_dir() . '/wiki-archive-src-' . bin2hex(random_bytes(4));
        mkdir($sourceDir);
        $zipPath = sys_get_temp_dir() . '/wiki-archive-' . bin2hex(random_bytes(4)) . '.zip';

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('ZIP archive was not written');
            $this->helper->createZipFromDirectory($sourceDir, $zipPath);
        } finally {
            rmdir($sourceDir);
            self::assertFileDoesNotExist($zipPath);
        }
    }

    public function testCreateZipSkipsNonSplFileInfoEntries(): void
    {
        $sourceDir = sys_get_temp_dir() . '/wiki-archive-src-' . bin2hex(random_bytes(4));
        mkdir($sourceDir);
        file_put_contents($sourceDir . '/intro.md', '# Intro');

        $zipPath = sys_get_temp_dir() . '/wiki-archive-' . bin2hex(random_bytes(4)) . '.zip';

        try {
            $this->helper->createZipFromDirectory($sourceDir, $zipPath);
            self::assertFileExists($zipPath);
        } finally {
            unlink($sourceDir . '/intro.md');
            rmdir($sourceDir);
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
        }
    }

    public function testExtractZipRejectsPathTraversalEntries(): void
    {
        foreach (['../evil.md', 'docs/../../evil.md', '/etc/evil.md', 'C:/evil.md', '..\\evil.md'] as $entry) {
            $zipPath = $this->createZip(['ok.md' => 'ok', $entry => 'x']);
            $before  = glob(sys_get_temp_dir() . '/wiki-import-*') ?: [];

            try {
                $this->helper->extractZip($zipPath);
                self::fail('Expected entry ' . $entry . ' to be rejected.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('escapes the extraction directory', $e->getMessage());
                self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-import-*') ?: []);
            } finally {
                unlink($zipPath);
            }
        }
    }

    public function testExtractZipRejectsTooManyEntries(): void
    {
        $zipPath = $this->createZip(['a.md' => 'a', 'b.md' => 'b', 'c.md' => 'c']);
        $helper  = new WikiArchiveHelper(maxEntries: 2);

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('too many entries');
            $helper->extractZip($zipPath);
        } finally {
            unlink($zipPath);
        }
    }

    public function testExtractZipRejectsZipBombBeforeExtracting(): void
    {
        // 2 MiB of zeros compresses to a few KiB: a miniature ZIP bomb.
        $zipPath = $this->createZip(['bomb.md' => str_repeat("\0", 2 * 1024 * 1024), 'ok.md' => 'ok']);
        $helper  = new WikiArchiveHelper(maxUncompressedBytes: 1024 * 1024);
        $before  = glob(sys_get_temp_dir() . '/wiki-import-*') ?: [];

        try {
            self::assertLessThan(1024 * 1024, (int) filesize($zipPath));
            $helper->extractZip($zipPath);
            self::fail('Expected the ZIP bomb to be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('uncompressed size exceeds', $e->getMessage());
            self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-import-*') ?: []);
        } finally {
            unlink($zipPath);
        }
    }

    public function testExtractZipAcceptsArchiveWithinLimits(): void
    {
        $zipPath = $this->createZip(['a.md' => 'a', 'b.md' => 'b']);
        $helper  = new WikiArchiveHelper(maxEntries: 2, maxUncompressedBytes: 2);

        try {
            $extracted = $helper->extractZip($zipPath);
            self::assertFileExists($extracted . '/b.md');
            $helper->removeDirectory($extracted);
        } finally {
            unlink($zipPath);
        }
    }

    /**
     * Audit GV-L3: a tiny archive declaring one huge document is refused before anything reaches the temp dir.
     *
     * @param non-empty-string $name
     */
    #[DataProvider('markdownNames')]
    public function testExtractZipRefusesMarkdownOverTheDocumentLimitBeforeExtracting(string $name): void
    {
        $zipPath = $this->createZip([$name => str_repeat('a', 2048), 'ok.md' => 'ok']);
        $helper  = new WikiArchiveHelper(maxDocumentBytes: 2047);
        $before  = glob(sys_get_temp_dir() . '/wiki-import-*') ?: [];

        try {
            $helper->extractZip($zipPath);
            self::fail('Expected the document to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('exceeds the limit of 2047 bytes per document', $e->getMessage());
            self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-import-*') ?: []);
        } finally {
            unlink($zipPath);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function markdownNames(): iterable
    {
        yield 'root' => ['big.md'];
        yield 'nested' => ['a/b/big.md'];
        yield 'upper case: the format detector reads it too' => ['BIG.MD'];
        yield 'backslash path' => ['a\\big.md'];
    }

    public function testDocumentLimitIsInclusive(): void
    {
        $zipPath = $this->createZip(['exact.md' => str_repeat('a', 2048)]);
        $helper  = new WikiArchiveHelper(maxDocumentBytes: 2048);

        try {
            $extracted = $helper->extractZip($zipPath);
            self::assertSame(2048, filesize($extracted . '/exact.md'));
            $helper->removeDirectory($extracted);
        } finally {
            unlink($zipPath);
        }
    }

    /** Audit GV-M2: an entry that declares 100 bytes and holds 4 MiB is stopped by the bytes that really come out. */
    public function testEntryThatLiesAboutItsSizeIsStoppedAtTheDocumentLimit(): void
    {
        $zipPath = $this->lyingZip(['big.md' => [str_repeat('a', 4 * 1024 * 1024), 100]]);
        $helper  = new WikiArchiveHelper(maxDocumentBytes: 1024 * 1024);
        $before  = glob(sys_get_temp_dir() . '/wiki-import-*') ?: [];

        try {
            $helper->extractZip($zipPath);
            self::fail('Expected the entry to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('exceeds the limit of 1048576 bytes per document', $e->getMessage());
            self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-import-*') ?: []);
        } finally {
            unlink($zipPath);
        }
    }

    public function testEntriesThatLieAboutTheirSizeAreStoppedAtTheTotalLimit(): void
    {
        $body    = str_repeat('a', 800 * 1024);
        $zipPath = $this->lyingZip(['a.md' => [$body, 100], 'b.md' => [$body, 100]]);
        $helper  = new WikiArchiveHelper(maxUncompressedBytes: 1024 * 1024);
        $before  = glob(sys_get_temp_dir() . '/wiki-import-*') ?: [];

        try {
            $helper->extractZip($zipPath);
            self::fail('Expected the archive to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('uncompressed size exceeds', $e->getMessage());
            self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-import-*') ?: []);
        } finally {
            unlink($zipPath);
        }
    }

    public function testEntriesThatLieAreCheckedAgainstMemoryAfterExtraction(): void
    {
        $size    = (int) ((memory_get_usage(true) - memory_get_usage()) / 2) + 4 * 1024 * 1024;
        $zipPath = $this->lyingZip(['a.md' => [str_repeat('a', $size), 100], 'b.md' => [str_repeat('a', $size), 100]]);
        $helper  = new WikiArchiveHelper(maxDocumentBytes: $size);
        $before  = glob(sys_get_temp_dir() . '/wiki-import-*') ?: [];
        $limit   = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 3 * 1024 * 1024));

        try {
            $helper->extractZip($zipPath);
            self::fail('Expected the documents to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('do not fit in the memory limit', $e->getMessage());
            self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-import-*') ?: []);
        } finally {
            ini_set('memory_limit', $limit);
            unlink($zipPath);
        }
    }

    /** Audit GV-M2: nothing but Markdown reaches the disk, whatever it declares; the directories stay for the reader. */
    public function testOnlyMarkdownIsWrittenAndEveryDirectoryIsKept(): void
    {
        $zipPath = $this->lyingZip([
            'junk.bin'         => [str_repeat('a', 4 * 1024 * 1024), 100],
            'images/pic.png'   => ['png', 3],
            'empty/'           => ['', 0],
            'Export-1/page.MD' => ['# Page', 6],
        ]);

        try {
            $extracted = $this->helper->extractZip($zipPath);
            self::assertFileDoesNotExist($extracted . '/junk.bin');
            self::assertFileDoesNotExist($extracted . '/images/pic.png');
            self::assertDirectoryExists($extracted . '/images');
            self::assertDirectoryExists($extracted . '/empty');
            self::assertSame('# Page', file_get_contents($extracted . '/Export-1/page.MD'));
            $this->helper->removeDirectory($extracted);
        } finally {
            unlink($zipPath);
        }
    }

    /** The copy holds one chunk at a time, however large the entry. */
    public function testExtractionDoesNotBufferAnEntryInMemory(): void
    {
        $size    = 32 * 1024 * 1024;
        $zipPath = $this->lyingZip(['big.md' => [str_repeat('a', $size), 100]]);
        $helper  = new WikiArchiveHelper(maxDocumentBytes: $size);
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        try {
            $extracted = $helper->extractZip($zipPath);
            self::assertLessThan(2 * 1024 * 1024, memory_get_peak_usage() - $before);
            self::assertSame($size, filesize($extracted . '/big.md'));
            $helper->removeDirectory($extracted);
        } finally {
            unlink($zipPath);
        }
    }

    /**
     * @param array<string, array{string, int}> $entries
     */
    #[DataProvider('conflictingEntries')]
    public function testEntryThatCannotBeWrittenIsRefused(array $entries): void
    {
        $zipPath = $this->lyingZip($entries);
        $before  = glob(sys_get_temp_dir() . '/wiki-import-*') ?: [];

        try {
            $this->helper->extractZip($zipPath);
            self::fail('Expected the entry to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('cannot be extracted', $e->getMessage());
            self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-import-*') ?: []);
        } finally {
            unlink($zipPath);
        }
    }

    /**
     * @return iterable<string, array{array<string, array{string, int}>}>
     */
    public static function conflictingEntries(): iterable
    {
        yield 'a file holds the directory name' => [['a.md' => ['x', 1], 'a.md/b.md' => ['y', 1]]];
        yield 'a directory holds the file name' => [['a.md/' => ['', 0], 'a.md' => ['y', 1]]];
    }

    public function testCorruptEntryIsRefusedNotTruncated(): void
    {
        $zipPath = $this->lyingZip(['a.md' => [str_repeat('a', 4096), 4096]], garbage: true);
        $before  = glob(sys_get_temp_dir() . '/wiki-import-*') ?: [];

        try {
            $this->helper->extractZip($zipPath);
            self::fail('Expected the entry to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('cannot be extracted', $e->getMessage());
            self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-import-*') ?: []);
        } finally {
            unlink($zipPath);
        }
    }

    public function testNulInAnEntryNameIsNotABypass(): void
    {
        $zipPath = $this->lyingZip(["a.md\0.txt" => ['x', 1]]);

        try {
            $extracted = $this->helper->extractZip($zipPath);
            self::assertSame([], glob($extracted . '/*.txt') ?: []);
            $this->helper->removeDirectory($extracted);
        } catch (InvalidArgumentException $e) {
            self::assertNotSame('', $e->getMessage());
        } finally {
            unlink($zipPath);
        }
    }

    public function testSymlinkEntryIsWrittenAsAPlainFile(): void
    {
        $zipPath = $this->createZip(['link.md' => '/etc/passwd']);
        $zip     = new ZipArchive();
        $zip->open($zipPath);
        $zip->setExternalAttributesName('link.md', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $zip->close();

        try {
            $extracted = $this->helper->extractZip($zipPath);
            self::assertFalse(is_link($extracted . '/link.md'));
            self::assertSame('/etc/passwd', file_get_contents($extracted . '/link.md'));
            $this->helper->removeDirectory($extracted);
        } finally {
            unlink($zipPath);
        }
    }

    /**
     * Audit GV-L3: a real fatal error skips every finally; the extraction and the upload's copy still go. Its own PHP
     * process, since the fatal ends it.
     */
    public function testFatalErrorLeavesNoTempFiles(): void
    {
        $zipPath = $this->createZip(['a.md' => 'a']);
        $script  = $zipPath . '.php';
        $upload  = sys_get_temp_dir() . '/wiki-upload-' . bin2hex(random_bytes(8)) . '.zip';
        copy($zipPath, $upload);
        file_put_contents($script, sprintf(<<<'PHP'
            <?php
            require %s;
            $helper = new Nowo\WikiBundle\Interchange\WikiArchiveHelper();
            $helper->removeAtShutdown(%s);
            echo $helper->extractZip(%s), "\n";
            ini_set('memory_limit', '32M');
            str_repeat('x', 256 * 1024 * 1024);
            PHP, var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true), var_export($upload, true), var_export($zipPath, true)));

        try {
            $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg($script) . ' 2>&1');
            $dir    = strtok($output, "\n");
            self::assertIsString($dir);
            self::assertStringContainsString('/wiki-import-', $dir);
            self::assertStringContainsString('Allowed memory size', $output);
            clearstatcache();
            self::assertDirectoryDoesNotExist($dir);
            self::assertFileDoesNotExist($upload);
        } finally {
            unlink($zipPath);
            unlink($script);
            if (is_file($upload)) {
                unlink($upload);
            }
        }
    }

    /** What the shutdown callback does: runs after PHPUnit stops measuring, so it is also called directly. */
    public function testShutdownCleanupRemovesFilesAndDirectoriesAndIgnoresTheRest(): void
    {
        $remove = new ReflectionMethod(WikiArchiveHelper::class, 'removePath');
        $base   = sys_get_temp_dir() . '/wiki-shutdown-' . bin2hex(random_bytes(4));
        mkdir($base . '/dir/sub', 0700, true);
        file_put_contents($base . '/file', 'x');
        file_put_contents($base . '/target', 'x');
        symlink($base . '/dir/sub', $base . '/link');

        try {
            $remove->invoke($this->helper, $base . '/file');
            self::assertFileDoesNotExist($base . '/file');
            $remove->invoke($this->helper, $base . '/link');
            self::assertDirectoryExists($base . '/dir/sub', 'A link is never followed.');
            $remove->invoke($this->helper, $base . '/dir');
            self::assertDirectoryDoesNotExist($base . '/dir');
            $remove->invoke($this->helper, $base . '/missing');
            $this->helper->removeAtShutdown($base . '/missing');
        } finally {
            unlink($base . '/link');
            unlink($base . '/target');
            rmdir($base);
        }
    }

    /**
     * Worker mode (igor 0.11, REQ-RUNTIME-002): the pending paths never accumulate across requests. A path its caller
     * already removed is forgotten on the next call, and reset() removes and forgets the rest.
     */
    public function testPendingRemovalsDoNotAccumulateAndResetRemovesThem(): void
    {
        $pending = new ReflectionProperty(WikiArchiveHelper::class, 'pendingRemovals');
        $base    = sys_get_temp_dir() . '/wiki-pending-' . bin2hex(random_bytes(4));
        mkdir($base . '/dir', 0700, true);
        file_put_contents($base . '/dir/a.md', 'a');

        try {
            for ($i = 0; $i < 3; ++$i) {
                file_put_contents($base . '/file' . $i, 'x');
                $this->helper->removeAtShutdown($base . '/file' . $i);
                unlink($base . '/file' . $i);
            }
            $this->helper->removeAtShutdown($base . '/dir');
            self::assertSame([$base . '/dir' => true], $pending->getValue($this->helper));

            $this->helper->reset();
            self::assertDirectoryDoesNotExist($base . '/dir');
            self::assertSame([], $pending->getValue($this->helper));

            $this->helper->removeAtShutdown($base . '/missing');
            $this->helper->removePending();
            self::assertSame([], $pending->getValue($this->helper));
        } finally {
            rmdir($base);
        }
    }

    public function testDefaultDocumentLimitIsEightMebibytes(): void
    {
        self::assertSame(8 * 1024 * 1024, WikiArchiveHelper::DEFAULT_MAX_DOCUMENT_BYTES);

        $zipPath = $this->createZip(['big.md' => str_repeat("\0", WikiArchiveHelper::DEFAULT_MAX_DOCUMENT_BYTES + 1)]);

        try {
            $this->expectExceptionMessage('per document');
            $this->helper->extractZip($zipPath);
        } finally {
            unlink($zipPath);
        }
    }

    /** Audit GV-L3: what a killed request left is removed by the next import, and nothing else is. */
    public function testExtractZipSweepsStaleTempFilesOnly(): void
    {
        $tmp            = sys_get_temp_dir();
        $staleDir       = $tmp . '/wiki-import-' . bin2hex(random_bytes(8));
        $staleUpload    = $tmp . '/wiki-upload-' . bin2hex(random_bytes(8)) . '.zip';
        $freshDir       = $tmp . '/wiki-import-' . bin2hex(random_bytes(8));
        $foreignDir     = $tmp . '/wiki-import-keep-' . bin2hex(random_bytes(8));
        $victim         = $tmp . '/wiki-victim-' . bin2hex(random_bytes(8));
        $staleLink      = $tmp . '/wiki-import-' . bin2hex(random_bytes(8));
        $staleExport    = $tmp . '/wiki-export-' . bin2hex(random_bytes(8));
        $staleExportZip = $tmp . '/wiki-export-my-space-' . bin2hex(random_bytes(4)) . '.zip';
        $newlineName    = $tmp . '/wiki-upload-' . bin2hex(random_bytes(8)) . ".zip\n";
        // 2.17.0: the export of a selection, and an archive that was still being written.
        $staleBulk    = $tmp . '/wiki-bulk-export-' . bin2hex(random_bytes(8));
        $staleBulkZip = $staleBulk . '.zip';
        $stalePartial = $tmp . '/wiki-archive-' . bin2hex(random_bytes(8)) . '.part';
        $freshBulk    = $tmp . '/wiki-bulk-export-' . bin2hex(random_bytes(8));
        // What libzip left of one in 2.16 or earlier, and the upload in its directory.
        $staleLibzip    = $staleExportZip . '.a1b2c3.part';
        $staleUploadDir = $tmp . '/wiki-upload-' . bin2hex(random_bytes(8));
        file_put_contents($staleLibzip, 'x');
        file_put_contents($staleBulkZip, 'x');
        file_put_contents($staleExportZip, 'x');
        file_put_contents($newlineName, 'x');
        foreach ([$staleDir . '/sub', $freshDir, $foreignDir, $victim, $staleExport, $staleBulk, $freshBulk, $stalePartial, $staleUploadDir] as $dir) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($staleDir . '/sub/page.md', 'x');
        file_put_contents($staleBulk . '/page.md', 'x');
        file_put_contents($stalePartial . '/archive.zip', 'x');
        file_put_contents($staleUploadDir . '/archive.zip', 'x');
        file_put_contents($staleUpload, 'x');
        file_put_contents($victim . '/keep.txt', 'x');
        symlink($victim, $staleLink);
        $old = time() - 3700;
        foreach ([$staleDir, $staleUpload, $foreignDir, $victim, $staleExport, $staleExportZip, $newlineName, $staleBulk, $staleBulkZip, $stalePartial, $staleLibzip, $staleUploadDir] as $path) {
            touch($path, $old);
        }
        clearstatcache();

        $zipPath = $this->createZip(['a.md' => 'a']);

        try {
            $extracted = $this->helper->extractZip($zipPath);
            clearstatcache();
            self::assertDirectoryDoesNotExist($staleDir);
            self::assertFileDoesNotExist($staleUpload);
            self::assertDirectoryDoesNotExist($staleExport);
            self::assertFileDoesNotExist($staleExportZip);
            self::assertDirectoryDoesNotExist($staleBulk);
            self::assertFileDoesNotExist($staleBulkZip);
            self::assertDirectoryDoesNotExist($stalePartial);
            self::assertFileDoesNotExist($staleLibzip);
            self::assertDirectoryDoesNotExist($staleUploadDir);
            self::assertDirectoryExists($freshBulk, 'A recent directory may be a live export.');
            self::assertFileExists($newlineName, 'The name must match to its very end.');
            self::assertDirectoryExists($freshDir, 'A recent directory may be a live import.');
            self::assertDirectoryExists($foreignDir, 'Only the exact names of the bundle are removed.');
            self::assertFileExists($victim . '/keep.txt', 'A link is never followed.');
            self::assertTrue(is_link($staleLink));
            self::assertFileExists($extracted . '/a.md');
            $this->helper->removeDirectory($extracted);
        } finally {
            unlink($zipPath);
            unlink($staleLink);
            unlink($newlineName);
            foreach ([$freshDir, $foreignDir, $victim, $staleDir, $freshBulk] as $dir) {
                $this->helper->removeDirectory($dir);
            }
        }
    }

    /** Audit GV-L3: documents that cannot be read within memory_limit are refused; each one alone is within its limit. */
    public function testExtractZipRefusesDocumentsThatDoNotFitInMemory(): void
    {
        // Big enough for any gap between the real and the used memory, which depends on the tests that ran before.
        $size    = (int) ((memory_get_usage(true) - memory_get_usage()) / 2) + 4 * 1024 * 1024;
        $zipPath = $this->createZip(['a.md' => str_repeat('a', $size), 'b.md' => str_repeat('a', $size)]);
        $helper  = new WikiArchiveHelper(maxDocumentBytes: $size);
        $before  = glob(sys_get_temp_dir() . '/wiki-import-*') ?: [];
        $limit   = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 3 * 1024 * 1024));

        try {
            $helper->extractZip($zipPath);
            self::fail('Expected the documents to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('do not fit in the memory limit', $e->getMessage());
            self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-import-*') ?: []);
        } finally {
            ini_set('memory_limit', $limit);
            unlink($zipPath);
        }
    }

    public function testNoMemoryLimitSkipsTheMemoryCheck(): void
    {
        $zipPath = $this->createZip(['a.md' => 'a']);
        $limit   = ini_get('memory_limit');
        ini_set('memory_limit', '-1');

        try {
            $extracted = $this->helper->extractZip($zipPath);
            self::assertFileExists($extracted . '/a.md');
            $this->helper->removeDirectory($extracted);
        } finally {
            ini_set('memory_limit', $limit);
            unlink($zipPath);
        }
    }

    /** Audit GV-L4: one short name can hold thousands of directories; they are refused before anything is written. */
    public function testDirectoriesOverTheEntryLimitAreRefusedBeforeWriting(): void
    {
        $zipPath = $this->createZip(['a/b/c/d/page.md' => 'x']);
        $helper  = new WikiArchiveHelper(maxEntries: 3);
        $before  = glob(sys_get_temp_dir() . '/wiki-import-*') ?: [];

        try {
            $helper->extractZip($zipPath);
            self::fail('Expected the archive to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('too many directories (max 3)', $e->getMessage());
            self::assertSame($before, glob(sys_get_temp_dir() . '/wiki-import-*') ?: []);
        } finally {
            unlink($zipPath);
        }
    }

    /** The default limit against what the audit ran: nested directories under one short name, in a few entries. */
    public function testDefaultLimitRefusesNestedDirectoriesInOneEntry(): void
    {
        $zipPath = $this->createZip([str_repeat('d/', WikiArchiveHelper::DEFAULT_MAX_ENTRIES + 1) . 'page.md' => 'x']);

        try {
            $this->expectExceptionMessage('too many directories (max 10000)');
            $this->helper->extractZip($zipPath);
        } finally {
            unlink($zipPath);
        }
    }

    /** Audit GV-I17: `a/b/.` makes the directory a/b, so it counts both levels. */
    public function testAnEntryEndingInADotCountsItsWholePath(): void
    {
        $zipPath = $this->lyingZip(['a/b/.' => ['', 0]]);

        try {
            $this->expectExceptionMessage('too many directories (max 1)');
            (new WikiArchiveHelper(maxEntries: 1))->extractZip($zipPath);
        } finally {
            unlink($zipPath);
        }
    }

    /** A shared ancestor counts once, spelling does not matter, and a file is not a directory. */
    public function testDirectoriesExactlyAtTheLimitPassAndEachCountsOnce(): void
    {
        $zipPath = $this->createZip(['a/b/one.md' => '1', 'a/b/two.md' => '2', './a//b/three.md' => '3', 'a/c/' => '', 'root.md' => 'r', 'a/b/skip.png' => 'p']);
        $helper  = new WikiArchiveHelper(maxEntries: 6);

        try {
            $extracted = $helper->extractZip($zipPath);
            self::assertFileExists($extracted . '/a/b/three.md');
            self::assertDirectoryExists($extracted . '/a/c');
            $helper->removeDirectory($extracted);
        } finally {
            unlink($zipPath);
        }

        $zipPath = $this->createZip(['a/b/c/page.md' => 'x', 'a/b/other.md' => 'y']);
        try {
            $extracted = (new WikiArchiveHelper(maxEntries: 3))->extractZip($zipPath);
            self::assertFileExists($extracted . '/a/b/c/page.md');
            $helper->removeDirectory($extracted);
        } finally {
            unlink($zipPath);
        }
    }

    /** A legitimate archive with a deep tree passes under the default limit. */
    public function testDeepTreeWithinTheDefaultLimitPasses(): void
    {
        $entries = [];
        for ($i = 0; $i < 200; ++$i) {
            $entries['Export-1/section-' . $i . '/' . str_repeat('level/', 30) . 'page.md'] = '# Page ' . $i;
        }
        $zipPath = $this->createZip($entries);

        try {
            $extracted = $this->helper->extractZip($zipPath);
            self::assertFileExists($extracted . '/Export-1/section-199/' . str_repeat('level/', 30) . 'page.md');
            $this->helper->removeDirectory($extracted);
        } finally {
            unlink($zipPath);
        }
    }

    /** 2.11.0: a JSON outline export is a root metadata.json plus another root JSON file, by entry names only. */
    public function testIsJsonExport(): void
    {
        $cases = [
            'export'        => [['METADATA.JSON' => '{}', 'Docs.json' => '{}'], true],
            'metadata only' => [['metadata.json' => '{}'], false],
            'no metadata'   => [['Docs.json' => '{}', 'Other.json' => '{}'], false],
            'nested'        => [['x/metadata.json' => '{}', 'Docs.json' => '{}'], false],
        ];
        foreach ($cases as $case => [$entries, $expected]) {
            $zipPath = $this->createZip($entries);
            self::assertSame($expected, $this->helper->isJsonExport($zipPath), $case);
            unlink($zipPath);
        }
        self::assertFalse($this->helper->isJsonExport(sys_get_temp_dir() . '/missing-' . bin2hex(random_bytes(4)) . '.zip'));
        self::assertFalse(WikiArchiveHelper::isRootJson('a\\b.json'));
        self::assertSame(1024, (new WikiArchiveHelper(maxJsonBytes: 1024))->maxJsonBytes());
    }

    /** 2.11.0: a JSON export extracts its root JSON files and its uploads, nothing else. */
    public function testJsonExtractionWritesOnlyTheRootJsonAndTheUploads(): void
    {
        $zipPath = $this->createZip([
            'metadata.json'     => '{}',
            'Docs.json'         => '{"documents": {}}',
            'uploads/'          => '',
            'uploads/u/a/x.png' => 'png',
            'page.md'           => '# page',
            'other/y.png'       => 'y',
            'sub/inner.json'    => '{}',
        ]);

        try {
            $extracted = $this->helper->extractZip($zipPath, true);
            self::assertFileExists($extracted . '/metadata.json');
            self::assertFileExists($extracted . '/Docs.json');
            self::assertSame('png', file_get_contents($extracted . '/uploads/u/a/x.png'));
            self::assertFileDoesNotExist($extracted . '/page.md');
            self::assertDirectoryDoesNotExist($extracted . '/other');
            self::assertDirectoryDoesNotExist($extracted . '/sub');
            $this->helper->removeDirectory($extracted);
        } finally {
            unlink($zipPath);
        }
    }

    /** 2.11.0: a JSON file over the limit, declared or real, and JSON files that do not fit in memory are refused. */
    public function testJsonLimits(): void
    {
        $helper = new WikiArchiveHelper(maxJsonBytes: 1024);
        foreach ([$this->createZip(['metadata.json' => '{}', 'C.json' => str_repeat(' ', 2048)]), $this->lyingZip(['metadata.json' => ['{}', 2], 'C.json' => [str_repeat(' ', 4096), 100]])] as $zipPath) {
            try {
                $helper->extractZip($zipPath, true);
                self::fail('Expected the JSON file to be refused.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('exceeds the limit of 1024 bytes per JSON file', $e->getMessage());
            } finally {
                unlink($zipPath);
            }
        }

        $this->expectExceptionMessage('ZIP archive JSON files (1073741824 bytes) do not fit in the memory limit of this server.');
        $limit = ini_get('memory_limit');
        ini_set('memory_limit', '1G');

        try {
            $this->helper->assertJsonFitsInMemory(1073741824);
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /** Audit ZKU-v-1: the decoded JSON may take only a share of the free memory, less a reserve for the import. */
    public function testDecodedJsonKeepsHeadroomInMemory(): void
    {
        self::assertSame(WikiArchiveHelper::JSON_MEMORY_RESERVE, $this->helper->jsonMemoryReserve());
        self::assertSame(16 * 1048576 * 8, (new WikiArchiveHelper(maxDocumentBytes: 16 * 1048576))->jsonMemoryReserve());
        self::assertSame(2 * WikiArchiveHelper::JSON_CONTAINER_BYTES + 2 * WikiArchiveHelper::JSON_VALUE_BYTES + 2 * 25, WikiArchiveHelper::estimateDecodedBytes('{"a":[12345678901234567]}'));

        $limit = ini_get('memory_limit');
        // PHP refuses a limit under the memory it holds (a long run keeps freed chunks): never below that.
        ini_set('memory_limit', (string) max(memory_get_usage() + 268435456, memory_get_usage(true) + 1048576));

        try {
            $this->helper->assertDecodedJsonFitsInMemory(1048576);
            // Under the free memory (the old bound), but not under 75 % of it less the reserve.
            $this->expectException(WikiInterchangeException::class);
            $this->expectExceptionMessage('more than the memory limit of this server allows');
            $this->helper->assertDecodedJsonFitsInMemory(167772160);
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /** 2.11.0: entry names deeper than MAX_ENTRY_DEPTH are refused, whatever the format. */
    public function testEntriesNestedTooDeepAreRefused(): void
    {
        $zipPath = $this->createZip([str_repeat('d/', WikiArchiveHelper::MAX_ENTRY_DEPTH) . 'page.md' => 'x']);

        try {
            $this->expectExceptionMessage('is nested too deep (max 64 levels)');
            $this->helper->extractZip($zipPath, true);
        } finally {
            unlink($zipPath);
        }
    }

    /**
     * A ZIP whose local header and central directory say what the test wants: libzip writes the real bytes anyway.
     *
     * @param array<string, array{string, int}> $entries name => [real content, declared size]
     */
    private function lyingZip(array $entries, bool $garbage = false): string
    {
        $zipPath = sys_get_temp_dir() . '/wiki-archive-' . bin2hex(random_bytes(4)) . '.zip';
        $body    = '';
        $central = '';
        foreach ($entries as $name => [$content, $declared]) {
            $name       = (string) $name;
            $sum        = crc32($content);
            $compressed = $garbage ? str_repeat("\xFF", 64) : (string) gzdeflate($content, 6);
            $offset     = strlen($body);
            $body .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0, 8, 0, 0x21, $sum, strlen($compressed), $declared, strlen($name), 0) . $name . $compressed;
            $central .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, 8, 0, 0x21, $sum, strlen($compressed), $declared, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }
        file_put_contents($zipPath, $body . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($entries), count($entries), strlen($central), strlen($body), 0));

        return $zipPath;
    }

    /**
     * @param array<string, string> $entries
     */
    private function createZip(array $entries): string
    {
        $zipPath = sys_get_temp_dir() . '/wiki-archive-' . bin2hex(random_bytes(4)) . '.zip';
        $zip     = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $zipPath;
    }
}
