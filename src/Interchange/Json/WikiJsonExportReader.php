<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange\Json;

use JsonException;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Interchange\WikiInterchangeException;

use function array_is_list;
use function count;
use function explode;
use function file_get_contents;
use function filesize;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_string;
use function json_decode;
use function mb_substr;
use function min;
use function preg_match;
use function preg_replace;
use function realpath;
use function scandir;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function trim;

use const JSON_BIGINT_AS_STRING;
use const JSON_THROW_ON_ERROR;

/**
 * 2.11.0: reads a JSON outline export from a directory (an extracted ZIP, or a `wiki:import` source): the root
 * `metadata.json`, then every other root `.json` file as one collection `{collection, documents, attachments}`.
 *
 * Untrusted input: each JSON file is size-checked before it is read ({@see WikiArchiveHelper::maxJsonBytes()}), all of
 * them against `memory_limit`, and decoded with a depth limit ({@see self::MAX_JSON_DEPTH}); documents and attachments
 * are capped in number ({@see self::$maxItems}) and every field is type-checked. A collection file or a document that
 * cannot be used is reported (a failure of the import) and the rest is read. Stateless.
 */
final readonly class WikiJsonExportReader
{
    /** Deepest JSON nesting decoded (a ProseMirror node is two levels: the node and its `content` list). */
    public const MAX_JSON_DEPTH = 512;

    /** Longest id (document, attachment, parent) accepted. */
    private const MAX_ID_LENGTH = 100;

    /** Longest attachment key accepted. */
    private const MAX_KEY_LENGTH = 1024;

    /**
     * @param WikiArchiveHelper $archiveHelper JSON size limit and memory check
     * @param int $maxItems most documents, and most attachments, one export may hold
     */
    public function __construct(
        private WikiArchiveHelper $archiveHelper,
        private int $maxItems = WikiArchiveHelper::DEFAULT_MAX_ENTRIES,
    ) {
    }

    /**
     * Whether a directory holds a JSON outline export: a root `metadata.json` and at least one other root `.json` file.
     *
     * @param string $directory export root
     */
    public function isJsonExport(string $directory): bool
    {
        $files = $this->jsonFiles($directory);

        return $this->metadataFile($files) !== null && count($files) > 1;
    }

    /**
     * Reads the export.
     *
     * @param string $directory export root
     *
     * @throws WikiInterchangeException when the directory has no readable `metadata.json`, a JSON file is over the size
     *                                  limit, or the JSON files do not fit in memory
     */
    public function read(string $directory): WikiJsonExport
    {
        $files    = $this->jsonFiles($directory);
        $metadata = $this->metadataFile($files) ?? throw new WikiInterchangeException('Not a JSON outline export: metadata.json is missing.');

        $estimate = 0;
        foreach ($files as $file) {
            $size = (int) @filesize($directory . '/' . $file);
            if ($size > $this->archiveHelper->maxJsonBytes()) {
                throw new WikiInterchangeException(sprintf('JSON file "%s" exceeds the limit of %d bytes.', $file, $this->archiveHelper->maxJsonBytes()));
            }
            // Audit ZKU-L-1: the decoded size from the structure, one file in memory at a time, before any decoding.
            $estimate += WikiArchiveHelper::estimateDecodedBytes($this->raw($directory, $file) ?? '');
        }
        $this->archiveHelper->assertDecodedJsonFitsInMemory($estimate);

        if (!is_array($this->decode($directory, $metadata))) {
            throw new WikiInterchangeException('Not a JSON outline export: metadata.json is not a JSON object.');
        }

        $documents   = [];
        $attachments = [];
        $failures    = [];
        $failed      = 0;
        foreach ($files as $file) {
            if ($file === $metadata) {
                continue;
            }

            try {
                $collection = $this->decode($directory, $file);
            } catch (WikiInterchangeException $exception) {
                $failures[] = $exception->getMessage();
                ++$failed;

                continue;
            }

            if (!is_array($collection) || !isset($collection['documents']) || !is_array($collection['documents'])) {
                $failures[] = sprintf('%s: not a collection of the export, skipped.', $file);
                ++$failed;

                continue;
            }

            $failed += $this->readDocuments($file, $collection['documents'], $documents, $failures);
            if (isset($collection['attachments']) && is_array($collection['attachments'])) {
                $this->readAttachments($file, $collection['attachments'], $attachments, $failures);
            }
        }

        return new WikiJsonExport($documents, $attachments, $failures, $failed);
    }

    /**
     * The local path of a file of the export, or null when the key is not a plain path under `uploads/` of the export
     * root, or names no regular file there (path traversal, links and missing files are all null).
     *
     * @param string $directory export root
     * @param string $key attachment key (path inside the export)
     */
    public function resolveFile(string $directory, string $key): ?string
    {
        $key = str_replace('\\', '/', $key);
        if (
            str_contains($key, "\0")
            || !str_starts_with($key, WikiArchiveHelper::JSON_UPLOADS_DIR)
            || in_array('..', explode('/', $key), true)
            || in_array('.', explode('/', $key), true)
        ) {
            return null;
        }

        $root = realpath($directory);
        $path = $directory . '/' . $key;
        if ($root === false || !is_file($path) || is_link($path)) {
            return null;
        }

        $real = realpath($path);

        return $real !== false && str_starts_with($real, $root . '/') ? $real : null;
    }

    /**
     * @param array<mixed> $items
     * @param array<string, WikiJsonExportDocument> $documents
     * @param list<string> $failures one message per reason for this file (audit ZKU-v-4: an export of millions of
     *                               invalid items costs a counter, not a message each)
     *
     * @return int documents of the file that could not be used
     */
    private function readDocuments(string $file, array $items, array &$documents, array &$failures): int
    {
        $invalid    = 0;
        $duplicates = 0;
        foreach ($items as $key => $item) {
            if (count($documents) >= $this->maxItems) {
                $failures[] = sprintf('%s: more than %d documents, the rest was not read.', $file, $this->maxItems);

                break;
            }

            $id = is_array($item) ? $this->id($item['id'] ?? (is_string($key) ? $key : null)) : null;
            if (!is_array($item) || $id === null) {
                ++$invalid;

                continue;
            }
            if (isset($documents[$id])) {
                ++$duplicates;

                continue;
            }

            $urlId = $item['urlId'] ?? null;
            $data  = $item['data'] ?? null;

            $documents[$id] = new WikiJsonExportDocument(
                $id,
                is_string($urlId) && preg_match('/^[A-Za-z0-9]{1,64}$/D', $urlId) === 1 ? $urlId : null,
                $this->title($item['title'] ?? null),
                is_array($data) && !array_is_list($data) ? $data : [],
                $this->id($item['parentDocumentId'] ?? null),
                $file,
            );
        }
        if ($invalid > 0) {
            $failures[] = sprintf('%s: %d document(s) without a valid id skipped.', $file, $invalid);
        }
        if ($duplicates > 0) {
            $failures[] = sprintf('%s: %d document(s) with an id already read skipped.', $file, $duplicates);
        }

        return $invalid + $duplicates;
    }

    /**
     * @param array<mixed> $items
     * @param array<string, WikiJsonExportAttachment> $attachments
     * @param list<string> $failures
     */
    private function readAttachments(string $file, array $items, array &$attachments, array &$failures): void
    {
        foreach ($items as $key => $item) {
            if (count($attachments) >= $this->maxItems) {
                $failures[] = sprintf('%s: more than %d attachments, the rest was not read.', $file, $this->maxItems);

                return;
            }

            $id      = is_array($item) ? $this->id($item['id'] ?? (is_string($key) ? $key : null)) : null;
            $fileKey = is_array($item) ? ($item['key'] ?? null) : null;
            if ($id === null || !is_string($fileKey) || $fileKey === '' || strlen($fileKey) > self::MAX_KEY_LENGTH) {
                // Not a failure of any page: the pages that point at it report the missing file.
                continue;
            }

            $name = is_array($item) && is_string($item['name'] ?? null) ? $item['name'] : 'file';
            $attachments[$id] ??= new WikiJsonExportAttachment($id, $name, $fileKey);
        }
    }

    /**
     * The root `.json` files of the directory, regular files only, in name order.
     *
     * @return list<string>
     */
    private function jsonFiles(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (scandir($directory) ?: [] as $name) {
            $path = $directory . '/' . $name;
            if (WikiArchiveHelper::isRootJson($name) && is_file($path) && !is_link($path)) {
                $files[] = $name;
            }
        }

        return $files;
    }

    /**
     * The name of the metadata file among the root JSON files (any letter case), or null.
     *
     * @param list<string> $files
     */
    private function metadataFile(array $files): ?string
    {
        foreach ($files as $file) {
            if (strtolower($file) === WikiArchiveHelper::JSON_METADATA_FILE) {
                return $file;
            }
        }

        return null;
    }

    /**
     * The text of a root JSON file, never more than the limit plus one byte read; null when it cannot be read or is over.
     */
    private function raw(string $directory, string $file): ?string
    {
        // A length reserves its buffer up front: ask for the file's own size (plus one byte), never the whole limit.
        $raw = @file_get_contents($directory . '/' . $file, false, null, 0, min((int) @filesize($directory . '/' . $file), $this->archiveHelper->maxJsonBytes()) + 1);

        return $raw === false || strlen($raw) > $this->archiveHelper->maxJsonBytes() ? null : $raw;
    }

    /**
     * @throws WikiInterchangeException when the file cannot be read or is not JSON within the depth limit
     */
    private function decode(string $directory, string $file): mixed
    {
        $raw = $this->raw($directory, $file) ?? throw new WikiInterchangeException(sprintf('%s: cannot be read.', $file));

        try {
            return json_decode($raw, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new WikiInterchangeException(sprintf('%s: not valid JSON (or nested deeper than %d levels).', $file, self::MAX_JSON_DEPTH));
        }
    }

    private function id(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,' . self::MAX_ID_LENGTH . '}$/D', $value) === 1 ? $value : null;
    }

    private function title(mixed $value): string
    {
        $title = is_string($value) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)) : '';

        return $title === '' ? 'Untitled' : mb_substr($title, 0, 255);
    }
}
