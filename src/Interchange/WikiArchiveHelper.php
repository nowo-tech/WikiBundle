<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use ZipArchive;

use function array_filter;
use function array_keys;
use function array_slice;
use function array_values;
use function basename;
use function chmod;
use function clearstatcache;
use function count;
use function dirname;
use function explode;
use function fclose;
use function feof;
use function file_exists;
use function fileowner;
use function fopen;
use function fread;
use function fwrite;
use function hash;
use function implode;
use function in_array;
use function ini_get;
use function ini_parse_quantity;
use function is_dir;
use function is_link;
use function is_string;
use function max;
use function memory_get_usage;
use function mkdir;
use function preg_match;
use function readlink;
use function register_shutdown_function;
use function rename;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr_count;
use function time;

/**
 * ZIP helpers for Notion exports, JSON outline exports (2.11.0) and wiki download bundles.
 */
final class WikiArchiveHelper implements ResetInterface
{
    /** Maximum number of entries accepted in an imported ZIP archive. */
    public const DEFAULT_MAX_ENTRIES = 10000;

    /** Maximum total uncompressed size (bytes) accepted in an imported ZIP archive (512 MiB). */
    public const DEFAULT_MAX_UNCOMPRESSED_BYTES = 536870912;

    /** Maximum uncompressed size (bytes) of one Markdown document of an imported ZIP archive (8 MiB, audit GV-L3). */
    public const DEFAULT_MAX_DOCUMENT_BYTES = 8388608;

    /**
     * 2.11.0: maximum uncompressed size (bytes) of one JSON file of a JSON outline export (32 MiB). The import decodes
     * it whole; see {@see self::JSON_MEMORY_FACTOR}.
     */
    public const DEFAULT_MAX_JSON_BYTES = 33554432;

    /** 2.11.0: deepest entry path accepted in an imported ZIP archive, in path segments. */
    public const MAX_ENTRY_DEPTH = 64;

    /**
     * 2.11.0: what a decoded JSON file costs in memory per byte of JSON, at least for real exports (ProseMirror
     * documents: 4 to 8). Only the cheap check before extraction uses it; dense JSON costs far more (audit ZKU-L-1),
     * which the reader bounds from the structure ({@see self::estimateDecodedBytes()}).
     */
    public const JSON_MEMORY_FACTOR = 10;

    /**
     * 2.11.0 (audit ZKU-L-1): what one JSON object or array costs once decoded, at most, in bytes (a PHP array with its
     * bucket table; measured up to about 430 bytes for `{"type":"br"}`).
     */
    public const JSON_CONTAINER_BYTES = 512;

    /** 2.11.0 (audit ZKU-L-1): what one decoded value (a string, number or member) costs at most, in bytes. */
    public const JSON_VALUE_BYTES = 64;

    /**
     * 2.11.0 (audit ZKU-v-1): share of the free memory the decoded JSON may take; the rest is headroom (a hash table
     * holds its old and new buckets while it grows, which no structure count sees).
     */
    public const JSON_MEMORY_SHARE = 0.75;

    /** 2.11.0 (audit ZKU-v-1): memory always kept for the import itself (writer, conversion, ORM, uploads), at least. */
    public const JSON_MEMORY_RESERVE = 67108864;

    /** 2.11.0: the files of a JSON outline export: the folder its attachments are under. */
    public const JSON_UPLOADS_DIR = 'uploads/';

    /** 2.11.0: the root file that marks a JSON outline export. */
    public const JSON_METADATA_FILE = 'metadata.json';

    /** Temp files of an import older than this are leftovers of a killed request: a live one reads them in seconds. */
    private const STALE_TEMP_SECONDS = 3600;

    /**
     * What an import or export leaves in the temp dir when the request dies: extraction, upload copy, export files; and
     * what one of 2.16 or earlier did (the upload as a file, the file libzip writes an archive to: `….zip.a1b2c3.part`).
     */
    private const TEMP_NAME_PATTERN = '/^wiki-(?:(?:import|export|bulk-export)-[0-9a-f]{16}|upload-[0-9a-f]{16}(?:\.zip)?|archive-[0-9a-f]{16}\.part|(?:bulk-export-[0-9a-f]{16}|export-[a-z0-9-]+-[0-9a-f]{8})\.zip(?:\.[0-9A-Za-z]{6}\.part)?)$/D';

    /** 2.17.0: the private directory an archive is built in, beside its target ({@see self::createZipFromDirectory()}). */
    private const ARCHIVE_NAME_PATTERN = '/^wiki-archive-[0-9a-f]{16}\.part$/D';

    /** 2.17.0: links followed from the target of an archive, as many as Linux does. */
    private const MAX_LINKS = 40;

    /** What {@see self::writeEntry()} reads at a time: an entry is never held in memory. */
    private const COPY_CHUNK_BYTES = 65536;

    /**
     * Temp paths to remove if the process ends before their callers' finally (fatal error), keyed by path. Entries whose
     * path is gone are dropped on every new one and {@see self::reset()} clears it, so a worker keeps a handful at most.
     *
     * @var array<string, true>
     */
    private array $pendingRemovals = [];

    /**
     * Stores the ZIP-bomb limits applied when extracting imported archives, and registers the instance's single
     * shutdown handler (once per worker for the shared service, never per request: see {@see self::removeAtShutdown()}).
     *
     * @param int $maxEntries maximum number of entries in an imported archive
     * @param int $maxUncompressedBytes maximum declared total uncompressed size in bytes
     * @param int $maxDocumentBytes maximum declared uncompressed size of one Markdown document in bytes
     * @param int $maxJsonBytes 2.11.0: maximum uncompressed size of one JSON file of a JSON outline export in bytes
     */
    public function __construct(
        private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES,
        private readonly int $maxUncompressedBytes = self::DEFAULT_MAX_UNCOMPRESSED_BYTES,
        private readonly int $maxDocumentBytes = self::DEFAULT_MAX_DOCUMENT_BYTES,
        private readonly int $maxJsonBytes = self::DEFAULT_MAX_JSON_BYTES,
    ) {
        // @igor-ignore - One handler per instance (once per worker for the shared service), not per request; it only removes the pending paths, which never accumulate (see removeAtShutdown()).
        register_shutdown_function($this->removePending(...)); // @phpstan-ignore frankenphp.worker.noRegisterShutdownFunction (one handler per instance, only a shutdown function runs after a fatal error)
    }

    /**
     * Tells whether the path is an existing file with a {@code .zip} extension.
     *
     * @param string $path filesystem path
     *
     * @return bool true for an existing ZIP file path
     */
    public function isZipPath(string $path): bool
    {
        return is_file($path) && str_ends_with(strtolower($path), '.zip');
    }

    /**
     * 2.11.0: whether a ZIP archive has the layout of a JSON outline export: a root {@code metadata.json} and at least
     * one other root {@code .json} file. Reads the entry names only; an unreadable archive is not one.
     *
     * @param string $zipPath path of the ZIP archive
     */
    public function isJsonExport(string $zipPath): bool
    {
        $zip = new ZipArchive();
        if (!is_file($zipPath) || $zip->open($zipPath) !== true) {
            return false;
        }

        try {
            $names = [];
            for ($i = 0; $i < $zip->numFiles && $i <= $this->maxEntries; ++$i) {
                $name = $zip->getNameIndex($i);
                if (is_string($name) && self::isRootJson($name)) {
                    $names[strtolower($name)] = true;
                }
            }
        } finally {
            $zip->close();
        }

        return isset($names[self::JSON_METADATA_FILE]) && count($names) > 1;
    }

    /**
     * 2.11.0: whether an entry name is a JSON file at the root of the archive.
     *
     * @param string $name entry name, forward slashes
     */
    public static function isRootJson(string $name): bool
    {
        return !str_contains($name, '/') && !str_contains($name, '\\') && str_ends_with(strtolower($name), '.json');
    }

    /**
     * Extracts the Markdown documents of a ZIP archive into a new private temporary directory, after checking the
     * limits. Only {@code .md} files are written, the only files an import reads, and every directory an entry names
     * is created, since the reader's layout rules look at them. The limits are applied again to the bytes really
     * written: a ZIP can declare less than it holds (audit GV-M2).
     *
     * 2.11.0: with $jsonExport, the files of a JSON outline export instead — the root {@code .json} files (each up to
     * the JSON limit) and the files under {@code uploads/} (only their own directories are created); nothing else.
     *
     * @param string $zipPath path of the ZIP archive
     * @param bool $jsonExport 2.11.0: extract a JSON outline export instead of Markdown documents
     *
     * @throws WikiInterchangeException when the archive is missing, unreadable or exceeds the limits
     * @throws RuntimeException when the temporary directory cannot be created or the disk cannot be written
     *
     * @return string path of the temporary directory holding the extracted files
     */
    public function extractZip(string $zipPath, bool $jsonExport = false): string
    {
        if (!is_file($zipPath)) {
            throw new WikiInterchangeException('Archive file not found.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new WikiInterchangeException('Unable to open ZIP archive.');
        }

        try {
            $this->assertWithinLimits($zip, $jsonExport);

            $targetDir = sys_get_temp_dir() . '/wiki-import-' . bin2hex(random_bytes(8));
            // @codeCoverageIgnoreStart
            if (!mkdir($targetDir, 0700, true) && !is_dir($targetDir)) {
                throw new RuntimeException('Unable to create temporary directory.');
            }
            // @codeCoverageIgnoreEnd

            $this->removeAtShutdown($targetDir);
            $this->removeStaleTempFiles($targetDir, self::TEMP_NAME_PATTERN);

            try {
                if ($jsonExport) {
                    $this->extractJsonExport($zip, $targetDir);
                } else {
                    $this->extractDocuments($zip, $targetDir);
                }
            } catch (Throwable $e) {
                $this->removeDirectory($targetDir);

                throw $e;
            }
        } finally {
            $zip->close();
        }

        return $targetDir;
    }

    /**
     * 2.17.0: creates a directory only this user can enter, whatever the umask and from its first moment, so that the files
     * in it need no mode of their own while they are written. Removed when the process ends, like
     * {@see self::removeAtShutdown()}; the caller removes it before.
     *
     * @internal
     *
     * @param string $path the new directory, in an existing one
     *
     * @return bool false when it cannot be created, or something has its name
     */
    public function createPrivateDirectory(string $path): bool
    {
        if (!@mkdir($path, 0o700)) {
            return false;
        }
        $this->removeAtShutdown($path);

        return true;
    }

    /**
     * Removes a temp file or directory when the process ends, for a fatal error (memory, time limit) that skips the
     * callers' finally (audit GV-L3). Does nothing if the caller has removed it by then. Worker mode (REQ-RUNTIME-002):
     * the instance's single shutdown handler (registered by the constructor) removes whatever is still pending; the
     * paths already removed are forgotten on every call and {@see self::reset()} clears the rest, so nothing
     * accumulates across requests.
     *
     * @param string $path temp file or directory
     */
    public function removeAtShutdown(string $path): void
    {
        foreach (array_keys($this->pendingRemovals) as $pending) {
            if (!file_exists($pending)) {
                unset($this->pendingRemovals[$pending]);
            }
        }
        $this->pendingRemovals[$path] = true;
    }

    /**
     * Removes the temp paths still pending (the shutdown handler, and {@see self::reset()} between worker requests,
     * once their callers are done with them). Best effort: a path another process removed must not fail the caller.
     */
    public function removePending(): void
    {
        $paths                 = array_keys($this->pendingRemovals);
        $this->pendingRemovals = [];
        foreach ($paths as $path) {
            try {
                $this->removePath($path);
                // @codeCoverageIgnoreStart
            } catch (Throwable) {
                continue;
            }
            // @codeCoverageIgnoreEnd
        }
    }

    /**
     * Worker mode: removes what the previous request left pending. The shutdown handler stays registered: it is per
     * instance, not per request.
     */
    public function reset(): void
    {
        $this->removePending();
        $this->pendingRemovals = [];
    }

    /**
     * Writes the Markdown entries, one bounded chunk at a time, counting the bytes that really come out of each.
     *
     * @throws WikiInterchangeException when an entry cannot be read or written, or goes over a limit
     */
    private function extractDocuments(ZipArchive $zip, string $targetDir): void
    {
        $written = 0;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            // @codeCoverageIgnoreStart
            if ($stat === false) {
                throw new WikiInterchangeException('Unable to read ZIP archive entry.');
            }
            // @codeCoverageIgnoreEnd

            $name     = $stat['name'];
            $document = !str_ends_with($name, '/') && $this->isMarkdown($name);
            $this->createDirectory($targetDir . '/' . (str_ends_with($name, '/') ? $name : dirname($name)), $name);
            if ($document) {
                $written += $this->writeEntry($zip, $i, $name, $targetDir . '/' . $name, $written, $this->maxDocumentBytes, 'document');
            }
        }

        $this->assertFitsInMemory($written);
    }

    /**
     * 2.11.0: writes the root JSON files and the files under {@code uploads/} of a JSON outline export, one bounded
     * chunk at a time; every other entry is left in the archive.
     *
     * @throws WikiInterchangeException when an entry cannot be read or written, or goes over a limit
     */
    private function extractJsonExport(ZipArchive $zip, string $targetDir): void
    {
        $written = 0;
        $json    = 0;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            // @codeCoverageIgnoreStart
            if ($stat === false) {
                throw new WikiInterchangeException('Unable to read ZIP archive entry.');
            }
            // @codeCoverageIgnoreEnd

            $name = $stat['name'];
            if (str_ends_with($name, '/')) {
                continue;
            }
            if (self::isRootJson($name)) {
                $bytes = $this->writeEntry($zip, $i, $name, $targetDir . '/' . $name, $written, $this->maxJsonBytes, 'JSON file');
                $json += $bytes;
                $written += $bytes;
            } elseif (str_starts_with($name, self::JSON_UPLOADS_DIR)) {
                $this->createDirectory($targetDir . '/' . dirname($name), $name);
                $written += $this->writeEntry($zip, $i, $name, $targetDir . '/' . $name, $written, $this->maxUncompressedBytes, 'file');
            }
        }

        $this->assertJsonFitsInMemory($json);
    }

    /**
     * @throws WikiInterchangeException when the directory cannot be created (a file holds its name)
     */
    private function createDirectory(string $directory, string $entry): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new WikiInterchangeException(sprintf('ZIP archive entry "%s" cannot be extracted.', $entry));
        }
    }

    /**
     * Copies one entry to the disk without holding it in memory, stopping before a limit is passed.
     *
     * @param int $writtenBefore bytes of the archive written so far
     * @param int $maxBytes 2.11.0: the limit of this entry
     * @param string $kind 2.11.0: what the entry is, for the message ("document", "JSON file", "file")
     *
     * @throws WikiInterchangeException when the entry cannot be read (encrypted, corrupt) or goes over a limit
     * @throws RuntimeException when the disk cannot be written
     *
     * @return int bytes written
     */
    private function writeEntry(ZipArchive $zip, int $index, string $name, string $path, int $writtenBefore, int $maxBytes, string $kind): int
    {
        $source = @$zip->getStreamIndex($index);
        $target = @fopen($path, 'w');
        if ($source === false || $target === false) {
            throw new WikiInterchangeException(sprintf('ZIP archive entry "%s" cannot be extracted.', $name));
        }

        $bytes = 0;

        try {
            while (!feof($source)) {
                $chunk = @fread($source, self::COPY_CHUNK_BYTES);
                if ($chunk === false) {
                    throw new WikiInterchangeException(sprintf('ZIP archive entry "%s" cannot be extracted.', $name));
                }

                $bytes += strlen($chunk);
                if ($bytes > $maxBytes) {
                    throw new WikiInterchangeException(sprintf('ZIP archive entry "%s" exceeds the limit of %d bytes per %s.', $name, $maxBytes, $kind));
                }
                if ($writtenBefore + $bytes > $this->maxUncompressedBytes) {
                    throw new WikiInterchangeException(sprintf('ZIP archive uncompressed size exceeds the limit of %d bytes.', $this->maxUncompressedBytes));
                }
                // @codeCoverageIgnoreStart
                if (fwrite($target, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Unable to extract ZIP archive.');
                }
                // @codeCoverageIgnoreEnd
            }
        } finally {
            fclose($source);
            $closed = fclose($target);
        }
        // @codeCoverageIgnoreStart
        // 2.17.0: a disk that fills up may only say so when the file is closed.
        if (!$closed) {
            throw new RuntimeException('Unable to extract ZIP archive.');
        }
        // @codeCoverageIgnoreEnd

        return $bytes;
    }

    private function isMarkdown(string $name): bool
    {
        return str_ends_with(strtolower($name), '.md');
    }

    private function removePath(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            $this->removeDirectory($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * Rejects ZIP bombs and path traversal before anything is written: caps the entry count, the distinct directories
     * and the declared total
     * uncompressed size, caps the declared size of each Markdown document and of all of them against
     * {@code memory_limit}, since the import reads them whole (audit GV-L3), and refuses absolute, {@code ..} and NUL
     * entry names. Declared sizes can lie, so {@see self::writeEntry()} applies the same limits to the real bytes.
     *
     * 2.11.0: entry names deeper than {@see self::MAX_ENTRY_DEPTH} segments are refused; with $jsonExport the root JSON
     * files are held to the JSON limit and to {@code memory_limit} instead of the Markdown documents.
     */
    private function assertWithinLimits(ZipArchive $zip, bool $jsonExport = false): void
    {
        if ($zip->numFiles > $this->maxEntries) {
            throw new WikiInterchangeException(sprintf('ZIP archive has too many entries (%d, max %d).', $zip->numFiles, $this->maxEntries));
        }

        $total       = 0;
        $markdown    = 0;
        $json        = 0;
        $directories = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            // @codeCoverageIgnoreStart
            if ($stat === false) {
                throw new WikiInterchangeException('Unable to read ZIP archive entry.');
            }
            // @codeCoverageIgnoreEnd

            $name = str_replace('\\', '/', $stat['name']);
            if (str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name) === 1 || in_array('..', explode('/', $name), true)) {
                throw new WikiInterchangeException(sprintf('ZIP archive entry "%s" escapes the extraction directory.', $stat['name']));
            }

            $this->countDirectories($name, $directories);
            if (substr_count(rtrim($name, '/'), '/') >= self::MAX_ENTRY_DEPTH) {
                throw new WikiInterchangeException(sprintf('ZIP archive entry "%s" is nested too deep (max %d levels).', $stat['name'], self::MAX_ENTRY_DEPTH));
            }

            $total += $stat['size'];
            if ($total > $this->maxUncompressedBytes) {
                throw new WikiInterchangeException(sprintf('ZIP archive uncompressed size exceeds the limit of %d bytes.', $this->maxUncompressedBytes));
            }

            if ($jsonExport) {
                if (self::isRootJson($name)) {
                    if ($stat['size'] > $this->maxJsonBytes) {
                        throw new WikiInterchangeException(sprintf('ZIP archive entry "%s" exceeds the limit of %d bytes per JSON file.', $stat['name'], $this->maxJsonBytes));
                    }
                    $json += $stat['size'];
                }

                continue;
            }

            if (!$this->isMarkdown($name)) {
                continue;
            }

            if ($stat['size'] > $this->maxDocumentBytes) {
                throw new WikiInterchangeException(sprintf('ZIP archive entry "%s" exceeds the limit of %d bytes per document.', $stat['name'], $this->maxDocumentBytes));
            }
            $markdown += $stat['size'];
        }

        if ($jsonExport) {
            $this->assertJsonFitsInMemory($json);

            return;
        }

        $this->assertFitsInMemory($markdown);
    }

    /**
     * 2.11.0: a first, cheap refusal from the sizes the archive declares ({@see self::JSON_MEMORY_FACTOR}, a lower
     * bound) before anything is extracted; the reader then checks the real structure
     * ({@see self::assertDecodedJsonFitsInMemory()}) before decoding.
     *
     * @param int $jsonBytes size of the archive's root JSON files
     *
     * @throws WikiInterchangeException when they do not fit
     */
    public function assertJsonFitsInMemory(int $jsonBytes): void
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if ($limit > 0 && $jsonBytes * self::JSON_MEMORY_FACTOR > $limit - memory_get_usage()) {
            throw new WikiInterchangeException(sprintf('ZIP archive JSON files (%d bytes) do not fit in the memory limit of this server.', $jsonBytes));
        }
    }

    /**
     * 2.11.0 (audit ZKU-L-1): an upper bound of the memory a JSON text takes once decoded, from its structure rather
     * than its size: every object or array at {@see self::JSON_CONTAINER_BYTES}, every member or string at
     * {@see self::JSON_VALUE_BYTES}, plus twice the text. Dense small objects decode at over 50 bytes per byte, which a
     * size factor alone cannot bound.
     *
     * @param string $json JSON text (not decoded)
     */
    public static function estimateDecodedBytes(string $json): int
    {
        return (substr_count($json, '{') + substr_count($json, '[')) * self::JSON_CONTAINER_BYTES
            + (substr_count($json, ',') + substr_count($json, '"')) * self::JSON_VALUE_BYTES
            + strlen($json) * 2;
    }

    /**
     * 2.11.0 (audit ZKU-L-1, ZKU-v-1): refuses JSON whose estimated decoded size ({@see self::estimateDecodedBytes()},
     * summed over the files) does not fit in {@see self::JSON_MEMORY_SHARE} of the free {@code memory_limit} less a
     * reserve for the rest of the import ({@see self::jsonMemoryReserve()}), before anything is decoded. Without a memory limit
     * ({@code -1}) nothing is checked: the host chose no bound.
     *
     * @param int $estimatedBytes estimated decoded size of all the JSON files
     *
     * @throws WikiInterchangeException when it does not fit
     */
    public function assertDecodedJsonFitsInMemory(int $estimatedBytes): void
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if ($limit > 0 && $estimatedBytes > ($limit - memory_get_usage()) * self::JSON_MEMORY_SHARE - $this->jsonMemoryReserve()) {
            throw new WikiInterchangeException(sprintf('The JSON files of the export would need about %d bytes once decoded, more than the memory limit of this server allows.', $estimatedBytes));
        }
    }

    /**
     * 2.11.0 (audit ZKU-v-1): memory kept free for the import besides the decoded JSON: eight converted documents, at
     * least {@see self::JSON_MEMORY_RESERVE}.
     */
    public function jsonMemoryReserve(): int
    {
        return max(self::JSON_MEMORY_RESERVE, 8 * $this->maxDocumentBytes);
    }

    /**
     * 2.11.0: the largest JSON file of a JSON outline export, in bytes (the reader of a directory source applies it).
     *
     * @return positive-int
     */
    public function maxJsonBytes(): int
    {
        return max(1, $this->maxJsonBytes);
    }

    /**
     * Adds the directories an entry names to the set, and refuses more than the entry limit (audit GV-L4): one short
     * name can hold thousands of nested directories, at a block of disk each. From the deepest up, stopping at one
     * already seen, whose ancestors are too. Hashed, so the set stays small however long the names are.
     *
     * @param string $name entry name, with forward slashes
     * @param array<string, true> $directories hashes of the directories seen
     *
     * @throws WikiInterchangeException over the limit
     */
    private function countDirectories(string $name, array &$directories): void
    {
        $parts = array_values(array_filter(explode('/', $name), static fn (string $part): bool => $part !== '' && $part !== '.'));
        $depth = str_ends_with($name, '/') || str_ends_with($name, '/.') ? count($parts) : count($parts) - 1;

        for (; $depth > 0; --$depth) {
            $key = hash('sha256', implode('/', array_slice($parts, 0, $depth)), true);
            if (isset($directories[$key])) {
                return;
            }

            $directories[$key] = true;
            if (count($directories) > $this->maxEntries) {
                throw new WikiInterchangeException(sprintf('ZIP archive names too many directories (max %d).', $this->maxEntries));
            }
        }
    }

    /**
     * Refuses documents that do not fit in {@code memory_limit}, as a clean refusal instead of a fatal error part way
     * through. The reader keeps every body in memory and holds one file twice while parsing it; twice the sum is a
     * margin above that. An import that writes these documents needs more still (measured under 256M: 25 MB finished,
     * 50 MB did not, and this refuses from about 85 MB). It can refuse an archive that would have finished writing
     * little or nothing, such as a re-import where every slug exists, or Notion {@code .md} files that are never read;
     * raising {@code memory_limit} is the way out.
     *
     * @param int $markdownBytes declared size of the archive's Markdown documents
     */
    private function assertFitsInMemory(int $markdownBytes): void
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if ($limit > 0 && $markdownBytes * 2 > $limit - memory_get_usage()) {
            throw new WikiInterchangeException(sprintf('ZIP archive Markdown documents (%d bytes) do not fit in the memory limit of this server.', $markdownBytes));
        }
    }

    /**
     * Removes the temp files an import or export left behind when its request was killed (audit GV-L3, GV-I12): only this process
     * owner's, by exact name, older than {@see self::STALE_TEMP_SECONDS}, never through a link. Best effort: a
     * concurrent sweep may get there first, which must not fail the import.
     *
     * @param string $ownDir the directory just created for this import or archive: its siblings are looked at, and it
     *                       tells the owner without ext-posix
     * @param non-empty-string $names pattern of the names to remove
     */
    private function removeStaleTempFiles(string $ownDir, string $names): void
    {
        $owner  = fileowner($ownDir);
        $cutoff = time() - self::STALE_TEMP_SECONDS;

        foreach (@scandir(dirname($ownDir)) ?: [] as $entry) {
            $path = dirname($ownDir) . '/' . $entry;
            if (preg_match($names, $entry) !== 1 || is_link($path) || @fileowner($path) !== $owner || @filemtime($path) >= $cutoff) {
                continue;
            }

            try {
                $this->removePath($path);
                // @codeCoverageIgnoreStart
            } catch (Throwable) {
                continue;
            }
            // @codeCoverageIgnoreEnd
        }
    }

    /**
     * Writes the directory tree into a ZIP archive (overwriting it) readable by the owner only.
     *
     * 2.17.0: all or nothing. The archive is built next to its target and takes its place only once it is complete, so
     * a failure leaves no partial archive and an older one stays as it was. It is built in a directory only this user can
     * enter: libzip gives its file the mode of the umask, which is shared by the whole process and is not changed. Always
     * beside the target, never on another disk: a directory in which nothing can be created is a failure, as before.
     *
     * @param string $sourceDir directory to archive
     * @param string $zipPath path of the ZIP archive to create
     *
     * @throws WikiInterchangeException when the source directory does not exist
     * @throws RuntimeException when the archive cannot be created, or was not written (1.15.1: ZipArchive writes no
     *                          file for an empty directory, so callers would otherwise get a path that does not exist);
     *                          2.17.0: when a file or directory cannot be added to it
     */
    public function createZipFromDirectory(string $sourceDir, string $zipPath): void
    {
        if (!is_dir($sourceDir)) {
            throw new WikiInterchangeException('Export directory not found.');
        }
        if (is_dir($zipPath)) {
            throw new RuntimeException('Unable to create ZIP archive.');
        }

        // On the disk of the target: a rename replaces it in one step.
        $target  = self::linkTarget($zipPath);
        $private = dirname($target) . '/wiki-archive-' . bin2hex(random_bytes(8)) . '.part';
        $partial = $private . '/archive.zip';
        if (!$this->createPrivateDirectory($private)) {
            throw new RuntimeException('Unable to create ZIP archive.');
        }

        try {
            // What a killed export left here: nothing else looks at a directory other than the temp dir.
            $this->removeStaleTempFiles($private, self::ARCHIVE_NAME_PATTERN);
            $this->writeZip(rtrim($sourceDir, '/\\'), $partial);
            // Exported spaces may be private: owner-only, whatever the umask (the archive sits in the shared temp dir).
            chmod($partial, 0o600);
            if (!@rename($partial, $target)) {
                throw new RuntimeException('Unable to create ZIP archive.');
            }
        } finally {
            $this->removeDirectory($private);
        }
        // is_file() of a caller may have cached an older archive's stat; later stat calls (fileperms, BinaryFileResponse)
        // must see this one.
        clearstatcache(true, $zipPath);
    }

    /**
     * The file a target that is a link stands for, also when it does not exist yet: the archive takes the place of that
     * file, not of the link, as ZipArchive does.
     *
     * @throws RuntimeException when the links go round
     */
    private static function linkTarget(string $path): string
    {
        for ($links = 0; is_link($path); ++$links) {
            $to = (string) readlink($path);
            if ($links === self::MAX_LINKS || $to === '') {
                throw new RuntimeException('Unable to create ZIP archive.');
            }
            $path = preg_match('#^(?:[A-Za-z]:|[/\\\\])#', $to) === 1 ? $to : dirname($path) . '/' . $to;
        }

        return $path;
    }

    /**
     * Destroying an open ZipArchive writes what was added so far, so on a failure too it is closed here, emptied, before
     * the caller removes its directory.
     *
     * @throws RuntimeException when the archive cannot be created or an entry cannot be added to it
     */
    private function writeZip(string $sourceDir, string $zipPath): void
    {
        $zip = new ZipArchive();
        // @codeCoverageIgnoreStart
        // A new file in the directory just created for it.
        if (@$zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create ZIP archive.');
        }
        // @codeCoverageIgnoreEnd

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
            );

            // SKIP_DOTS: every entry is a real child of $sourceDir, so $relative is never empty.
            /** @var SplFileInfo $file RecursiveDirectoryIterator yields SplFileInfo (default flags) */
            foreach ($iterator as $file) {
                // An archive written into its own source does not hold the directory it is built in.
                if ($file->getFilename() === basename(dirname($zipPath))) {
                    continue;
                }
                $path     = $file->getPathname();
                $relative = ltrim(substr($path, strlen($sourceDir)), '/\\');

                if (!($file->isDir() ? $zip->addEmptyDir($relative) : @$zip->addFile($path, $relative))) {
                    throw new RuntimeException('Unable to add a file to the ZIP archive.');
                }
            }
        } catch (Throwable $exception) {
            // Nothing to write: close() would write what was added so far, on a disk that may be full.
            $zip->unchangeAll();
            @$zip->close();

            throw $exception;
        }

        if (!@$zip->close() || !is_file($zipPath)) {
            throw new RuntimeException('ZIP archive was not written (empty export directory?).');
        }
    }

    /**
     * Recursively deletes a directory and its contents; no-op when it does not exist.
     *
     * @param string $directory directory to remove
     */
    public function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $file RecursiveDirectoryIterator yields SplFileInfo (default flags) */
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }

        rmdir($directory);
    }
}
