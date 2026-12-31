<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange;

use FilesystemIterator;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function basename;
use function in_array;
use function rtrim;
use function str_starts_with;
use function strcasecmp;
use function strtolower;

/**
 * Heuristically detects Outline vs Notion export layouts.
 */
final readonly class WikiFormatDetector
{
    /**
     * Stores the front matter parser used to inspect Markdown files.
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
     * Scores the Markdown files of a directory tree and returns the most likely export format.
     *
     * Files named after their directory count for Notion, slug/parent front matter for Outline. A tie resolves to
     * Notion when every page below the root is named after its directory (2.17.0: the Notion export of this bundle, whose
     * pages have front matter too), otherwise to Outline.
     *
     * @param string $rootDir root directory of the export
     *
     * @throws WikiInterchangeException when a Markdown file is over the per-document limit
     *
     * @return WikiInterchangeFormat Notion or Outline
     */
    public function detect(string $rootDir): WikiInterchangeFormat
    {
        $notionScore  = 0;
        $outlineScore = 0;
        $folderPages  = false;
        $otherPages   = false;
        $folders      = [];
        $rootDir      = rtrim($rootDir, '/\\');
        $indexDirs    = [$rootDir, WikiDocumentTreeReader::exportRoot($rootDir)];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($rootDir, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file RecursiveDirectoryIterator yields SplFileInfo (default flags) */
        foreach ($iterator as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'md') {
                continue;
            }

            $dirName  = basename($file->getPath());
            $fileName = $file->getBasename('.md');
            if (strcasecmp($dirName, $fileName) === 0) {
                ++$notionScore;
                $folderPages = $folderPages || $file->getPath() !== $rootDir;
                // x.md and X.md in one folder: the Notion layout reads one page per folder.
                $otherPages                = $otherPages || isset($folders[$file->getPath()]);
                $folders[$file->getPath()] = true;
            } elseif (!str_starts_with($file->getFilename(), '.') && !(in_array($file->getPath(), $indexDirs, true) && $file->getFilename() === WikiExportIndexWriter::FILENAME && WikiExportIndexWriter::isIndexFile($file->getPathname()))) {
                // Neither a hidden file nor the index of the export: a page.
                $otherPages = true;
            }

            $parsed = $this->frontMatterParser->parse($this->fileReader->read($file->getPathname()));
            $meta   = $parsed['meta'];
            if (isset($meta['wiki_slug']) || isset($meta['wiki_parent']) || isset($meta['slug']) || isset($meta['parent'])) {
                ++$outlineScore;
            }
        }

        if ($notionScore > $outlineScore || ($notionScore === $outlineScore && $folderPages && !$otherPages)) {
            return WikiInterchangeFormat::Notion;
        }

        return WikiInterchangeFormat::Outline;
    }
}
