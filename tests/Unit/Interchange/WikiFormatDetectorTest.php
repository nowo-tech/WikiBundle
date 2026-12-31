<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Interchange;

use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Interchange\WikiExportIndexWriter;
use Nowo\WikiBundle\Interchange\WikiFormatDetector;
use Nowo\WikiBundle\Interchange\WikiFrontMatterParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function dirname;

final class WikiFormatDetectorTest extends TestCase
{
    public function testDetectsOutlineLayout(): void
    {
        $root = sys_get_temp_dir() . '/wiki-detect-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/intro.md', <<<'MD'
---
title: Intro
wiki_slug: intro
---
Body
MD);

        try {
            $format = (new WikiFormatDetector(new WikiFrontMatterParser()))->detect($root);
            self::assertSame(WikiInterchangeFormat::Outline, $format);
        } finally {
            unlink($root . '/intro.md');
            rmdir($root);
        }
    }

    public function testDetectsNotionLayout(): void
    {
        $root      = sys_get_temp_dir() . '/wiki-detect-' . bin2hex(random_bytes(4));
        $parentDir = $root . '/Parent Page';
        mkdir($parentDir, 0777, true);
        file_put_contents($parentDir . '/Parent Page.md', "# Parent\n\nText");

        try {
            $format = (new WikiFormatDetector(new WikiFrontMatterParser()))->detect($root);
            self::assertSame(WikiInterchangeFormat::Notion, $format);
        } finally {
            unlink($parentDir . '/Parent Page.md');
            rmdir($parentDir);
            rmdir($root);
        }
    }

    public function testIgnoresNonMarkdownFiles(): void
    {
        $root = sys_get_temp_dir() . '/wiki-detect-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/notes.txt', 'plain text');
        file_put_contents($root . '/intro.md', <<<'MD'
---
title: Intro
wiki_slug: intro
---
Body
MD);

        try {
            $format = (new WikiFormatDetector(new WikiFrontMatterParser()))->detect($root);
            self::assertSame(WikiInterchangeFormat::Outline, $format);
        } finally {
            unlink($root . '/notes.txt');
            unlink($root . '/intro.md');
            rmdir($root);
        }
    }

    public function testDetectsOutlineWhenSubdirectoriesExist(): void
    {
        $root = sys_get_temp_dir() . '/wiki-detect-' . bin2hex(random_bytes(4));
        mkdir($root);
        mkdir($root . '/assets');
        file_put_contents($root . '/intro.md', <<<'MD'
---
title: Intro
wiki_slug: intro
---
Body
MD);

        try {
            $format = (new WikiFormatDetector(new WikiFrontMatterParser()))->detect($root);
            self::assertSame(WikiInterchangeFormat::Outline, $format);
        } finally {
            rmdir($root . '/assets');
            unlink($root . '/intro.md');
            rmdir($root);
        }
    }

    /**
     * 2.17.0: as many documents named like their folder as documents with a slug.
     *
     * @param array<string, string> $files
     */
    #[DataProvider('ties')]
    public function testATieIsNotionOnlyWhenEveryPageIsNamedLikeItsFolder(array $files, WikiInterchangeFormat $expected, string $source = ''): void
    {
        $root = sys_get_temp_dir() . '/wiki-detect-' . bin2hex(random_bytes(4));
        foreach ($files as $file => $content) {
            (new Filesystem())->mkdir(dirname($root . '/' . $file));
            file_put_contents($root . '/' . $file, $content);
        }

        try {
            self::assertSame($expected, (new WikiFormatDetector(new WikiFrontMatterParser()))->detect($root . $source));
        } finally {
            (new Filesystem())->remove($root);
        }
    }

    /** @return iterable<string, array{0: array<string, string>, 1: WikiInterchangeFormat, 2?: string}> */
    public static function ties(): iterable
    {
        $page  = "---\ntitle: Page\nwiki_slug: page\nwiki_parent: ''\n---\nText";
        $index = WikiExportIndexWriter::MARKER . "\n\n# Wiki\n";

        yield 'Notion export with its index' => [['README.md' => $index, 'Guide/Guide.md' => $page, 'Guide/Set up/Set up.md' => $page], WikiInterchangeFormat::Notion];
        yield 'Notion export in a wrapper folder' => [['Export-1/README.md' => $index, 'Export-1/Guide/Guide.md' => $page], WikiInterchangeFormat::Notion];
        yield 'one top page titled like a wrapper folder' => [['README.md' => $index, 'Export plan/Export plan.md' => $page, 'Export plan/Step/Step.md' => $page], WikiInterchangeFormat::Notion];
        yield 'name in another case' => [['Guide/guide.md' => $page], WikiInterchangeFormat::Notion];
        yield 'hidden files are no pages' => [['Guide/Guide.md' => $page, '__MACOSX/Guide/._Guide.md' => 'x'], WikiInterchangeFormat::Notion];
        yield 'the source path ends in a slash' => [['guide/guide.md' => $page], WikiInterchangeFormat::Outline, '/guide/'];
        yield 'one page at the root, named like it' => [['guide/guide.md' => $page], WikiInterchangeFormat::Outline, '/guide'];
        yield 'flat Outline' => [['README.md' => $index, 'guide.md' => $page, 'set-up.md' => $page], WikiInterchangeFormat::Outline];
        yield 'nested Outline' => [['guide.md' => $page, 'guide/guide.md' => $page, 'guide/set-up.md' => $page], WikiInterchangeFormat::Outline];
        yield 'mixed, a tie' => [['Guide/Guide.md' => $page, 'other.md' => 'No front matter'], WikiInterchangeFormat::Outline];
        yield 'two pages in one folder that differ in case' => [['guide/guide.md' => $page, 'guide/Guide.md' => $page], WikiInterchangeFormat::Outline];
        yield 'an index inside the tree is a page' => [['Guide/Guide.md' => $page, 'Other/README.md' => $index], WikiInterchangeFormat::Outline];
        yield 'nothing but the index' => [['README.md' => $index], WikiInterchangeFormat::Outline];
        yield 'nothing' => [['notes.txt' => 'x'], WikiInterchangeFormat::Outline];
    }
}
