<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange;

use Nowo\WikiBundle\Enum\WikiInterchangeFormat;

use function array_filter;
use function array_values;
use function basename;
use function count;
use function is_dir;
use function is_file;
use function is_string;
use function scandir;
use function str_ends_with;
use function str_starts_with;
use function strlen;

use const DIRECTORY_SEPARATOR;

/**
 * Reads Outline/Notion directory trees into importable document nodes.
 */
final readonly class WikiDocumentTreeReader
{
    /**
     * Stores the front matter parser used to read Markdown files.
     *
     * @param WikiFrontMatterParser $frontMatterParser front matter parser
     * @param WikiMarkdownFileReader $fileReader bounded reader of the Markdown files (audit GV-L3)
     */
    public function __construct(
        private WikiFrontMatterParser $frontMatterParser,
        private WikiMarkdownFileReader $fileReader = new WikiMarkdownFileReader(),
    ) {
    }

    /**
     * Path of the README.md index of a wiki export at the (unwrapped) export root, relative to it; null when absent.
     * {@see self::read()} skips it, so the importer can report it as skipped (1.15.1).
     *
     * @param string $rootDir root directory of the export
     *
     * @return string|null {@code README.md} or null
     */
    public function exportIndex(string $rootDir): ?string
    {
        $index = self::exportRoot($rootDir) . DIRECTORY_SEPARATOR . WikiExportIndexWriter::FILENAME;

        return self::isRootIndex($index) ? WikiExportIndexWriter::FILENAME : null;
    }

    /**
     * Walks an export directory tree (unwrapping a single export wrapper folder) into document nodes, parents first.
     *
     * @param string $rootDir root directory of the export
     * @param WikiInterchangeFormat $format export layout (Outline or Notion)
     *
     * @throws WikiInterchangeException when a Markdown file is over the per-document limit
     *
     * @return list<WikiDocumentNode>
     */
    public function read(string $rootDir, WikiInterchangeFormat $format): array
    {
        $rootDir = self::exportRoot($rootDir);
        $nodes   = [];
        $this->walkDirectory($rootDir, $rootDir, null, $format, $nodes);

        usort($nodes, static fn (WikiDocumentNode $left, WikiDocumentNode $right): int => substr_count($left->relativePath, '/') <=> substr_count($right->relativePath, '/'));

        return $nodes;
    }

    /**
     * @param list<WikiDocumentNode> $nodes
     */
    private function walkDirectory(
        string $rootDir,
        string $currentDir,
        ?string $parentRelativePath,
        WikiInterchangeFormat $format,
        array &$nodes,
    ): void {
        $relativePath  = $this->relativePath($rootDir, $currentDir);
        $markdownFiles = $this->collectMarkdownFiles($currentDir, $format, $currentDir === $rootDir);

        foreach ($markdownFiles as $markdownFile) {
            $parsed     = $this->frontMatterParser->parse($this->fileReader->read($markdownFile));
            $meta       = $parsed['meta'];
            $title      = $this->stringMeta($meta, 'title');
            $slug       = $this->stringMeta($meta, 'wiki_slug') ?? $this->stringMeta($meta, 'slug');
            $parentSlug = $this->stringMeta($meta, 'wiki_parent') ?? $this->stringMeta($meta, 'parent');

            $title ??= $this->extractFirstHeading($parsed['body']) ?? basename($markdownFile, '.md');

            $fileRelativePath = $format === WikiInterchangeFormat::Notion
                ? $relativePath
                : ($relativePath === ''
                    ? ($slug ?? basename($markdownFile, '.md'))
                    : $relativePath . '/' . ($slug ?? basename($markdownFile, '.md')));

            $nodes[] = new WikiDocumentNode(
                $fileRelativePath,
                $parentRelativePath,
                $parsed['body'],
                $meta,
                $title,
                $slug,
                $parentSlug,
            );
        }

        $childParentPath = $markdownFiles !== [] ? $relativePath : $parentRelativePath;

        $entries = scandir($currentDir);
        // @codeCoverageIgnoreStart
        if ($entries === false) {
            return;
        }
        // @codeCoverageIgnoreEnd

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $path = $currentDir . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($path)) {
                continue;
            }

            $this->walkDirectory($rootDir, $path, $childParentPath, $format, $nodes);
        }
    }

    /**
     * The directory the pages of an export start in: the only folder of the root when it looks like the wrapper other
     * tools put around an export, or the root itself.
     *
     * @internal
     *
     * @param string $rootDir root directory of the export
     *
     * @return string the root or its wrapper folder
     */
    public static function exportRoot(string $rootDir): string
    {
        $markdownAtRoot = self::markdownFiles($rootDir, true);
        $directories    = array_values(array_filter(scandir($rootDir) ?: [], static function (string $entry) use ($rootDir): bool {
            if ($entry === '.' || $entry === '..') {
                return false;
            }

            return is_dir($rootDir . DIRECTORY_SEPARATOR . $entry);
        }));

        if ($markdownAtRoot === [] && count($directories) === 1 && self::isLikelyExportWrapper($directories[0])) {
            return $rootDir . DIRECTORY_SEPARATOR . $directories[0];
        }

        return $rootDir;
    }

    private static function isLikelyExportWrapper(string $directoryName): bool
    {
        return preg_match('/^(Export[\s-]|export[\s-]|Notion[\s-]|Part-\d)/', $directoryName) === 1;
    }

    /**
     * @return list<string>
     */
    private function collectMarkdownFiles(string $directory, WikiInterchangeFormat $format, bool $atRoot): array
    {
        if ($format === WikiInterchangeFormat::Notion) {
            $primary = $this->findPrimaryMarkdownFile($directory, $format, $atRoot);

            return $primary !== null ? [$primary] : [];
        }

        $markdownFiles = self::markdownFiles($directory, $atRoot);
        sort($markdownFiles);

        return $markdownFiles;
    }

    private function findPrimaryMarkdownFile(string $directory, WikiInterchangeFormat $format, bool $atRoot): ?string
    {
        $directoryName = basename($directory);
        $candidates    = [];

        if ($format === WikiInterchangeFormat::Notion) {
            $candidates[] = $directory . DIRECTORY_SEPARATOR . $directoryName . '.md';
        }

        $candidates[] = $directory . DIRECTORY_SEPARATOR . 'index.md';
        $candidates[] = $directory . DIRECTORY_SEPARATOR . 'README.md';

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && (!$atRoot || !self::isRootIndex($candidate))) {
                return $candidate;
            }
        }

        $markdownFiles = self::markdownFiles($directory, $atRoot);
        if (count($markdownFiles) === 1) {
            return $markdownFiles[0];
        }

        return null;
    }

    /**
     * Markdown files of a directory; at the export root, without the README.md index of a wiki export (1.15.1).
     *
     * @return list<string>
     */
    private static function markdownFiles(string $directory, bool $atRoot): array
    {
        $files = [];
        // 2.17.0: listed, not glob()bed: a folder name may hold the characters of a pattern ("[Draft] Notes").
        foreach (@scandir($directory) ?: [] as $entry) {
            // A directory named x.md is a folder, not an empty document (audit GV-I14).
            if (!str_starts_with($entry, '.') && str_ends_with($entry, '.md') && is_file($directory . DIRECTORY_SEPARATOR . $entry)) {
                $files[] = $directory . DIRECTORY_SEPARATOR . $entry;
            }
        }

        return $atRoot ? array_values(array_filter($files, static fn (string $file): bool => !self::isRootIndex($file))) : $files;
    }

    /**
     * Only {@code README.md} at the export root that starts with {@see WikiExportIndexWriter::MARKER} is the index:
     * a marker in any other file, or deeper in the tree, is page content (audit DV-I1).
     */
    private static function isRootIndex(string $file): bool
    {
        return basename($file) === WikiExportIndexWriter::FILENAME && WikiExportIndexWriter::isIndexFile($file);
    }

    private function relativePath(string $rootDir, string $path): string
    {
        $rootDir = rtrim($rootDir, '/\\');
        $path    = rtrim($path, '/\\');
        if ($path === $rootDir) {
            return '';
        }

        return ltrim(str_replace('\\', '/', substr($path, strlen($rootDir))), '/');
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function stringMeta(array $meta, string $key): ?string
    {
        if (!isset($meta[$key]) || !is_string($meta[$key]) || trim($meta[$key]) === '') {
            return null;
        }

        return trim($meta[$key]);
    }

    private function extractFirstHeading(string $body): ?string
    {
        if (preg_match('/^\s{0,3}#\s+(.+?)\s*$/m', $body, $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }
}
