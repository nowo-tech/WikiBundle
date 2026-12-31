<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Interchange;

use Normalizer;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;

use function array_push;
use function basename;
use function mb_check_encoding;
use function mb_convert_case;
use function mb_strcut;
use function preg_match;
use function preg_replace;
use function rtrim;
use function strcmp;
use function strlen;
use function strtolower;
use function trim;
use function usort;

use const MB_CASE_FOLD;

/**
 * 2.17.0: gives every page of a wiki export its own file name, once per export and before anything is written.
 *
 * The names of one directory never collide, also on a filesystem that ignores case or the Unicode form: the pages are
 * taken in slug order (unique in a space, kept by an import), first the ones whose own name is free, then the others,
 * with the first free {@code -N} suffix. Slug order, not the page order, so moving a page or another database collation
 * does not swap names. Only the exported pages count: a suffix never tells of a page the exporter may not read.
 *
 * Static and without state (worker mode).
 *
 * @internal
 */
final class WikiExportNames
{
    /** Longest name in bytes: what most filesystems take (255) minus {@code .md}. */
    public const MAX_NAME_BYTES = 252;

    /** Names Windows keeps for devices, whatever their extension: a suffix does not free them, a prefix does. */
    private const DEVICE_NAMES = '/^(?:CON|PRN|AUX|NUL|CONIN\$|CONOUT\$|(?:COM|LPT)(?:[0-9]|\xC2\xB9|\xC2\xB2|\xC2\xB3)) *(?:\.|$)/iD';

    /**
     * Plans the name of every page of the tree: the folder and file of a Notion page, the file of an Outline page.
     *
     * @param list<array{page: WikiPage, children: list<mixed>}> $tree the tree of the exported pages only
     * @param WikiInterchangeFormat $format Notion (one folder per page) or Outline (one directory for all)
     *
     * @return array<string, string> page id => final name without {@code .md}, for every page
     */
    public static function plan(array $tree, WikiInterchangeFormat $format): array
    {
        $names = [];
        if ($format === WikiInterchangeFormat::Notion) {
            // At the root only the index is a file; the pages are folders.
            self::planFolders($tree, WikiExportIndexWriter::FILENAME, $names);

            return $names;
        }

        $bases = [];
        foreach (self::flatten($tree) as $page) {
            $bases[] = [$page, self::withoutDeviceName($page->getSlug())];
        }
        // Every name gets `.md` here, so the index takes its own without it.
        self::allocate($bases, basename(WikiExportIndexWriter::FILENAME, '.md'), $names);

        return $names;
    }

    /**
     * @param list<array{page: WikiPage, children: list<mixed>}> $siblings
     * @param string $reserved the file already in their directory: the index, or their parent's own document
     * @param array<string, string> $names
     */
    private static function planFolders(array $siblings, string $reserved, array &$names): void
    {
        $bases = [];
        foreach ($siblings as $node) {
            $bases[] = [$node['page'], self::folderName($node['page']->getTitle())];
        }
        self::allocate($bases, $reserved, $names);

        foreach ($siblings as $node) {
            /** @var list<array{page: WikiPage, children: list<mixed>}> $children */
            $children = $node['children'];
            self::planFolders($children, $names[$node['page']->getId()] . '.md', $names);
        }
    }

    /**
     * @param list<array{WikiPage, string}> $bases the pages of one directory with the name each would have alone
     * @param array<string, string> $names
     */
    private static function allocate(array $bases, string $reserved, array &$names): void
    {
        usort($bases, static fn (array $left, array $right): int => strcmp($left[0]->getSlug(), $right[0]->getSlug()));

        $taken   = [self::key($reserved) => true];
        $renamed = [];
        foreach ($bases as [$page, $base]) {
            $key = self::key($base);
            if (isset($taken[$key])) {
                $renamed[] = [$page, $base];

                continue;
            }
            $taken[$key]           = true;
            $names[$page->getId()] = $base;
        }

        // Where the search goes on for the names cut to one stem, by the length of the suffix (it decides the cut), so
        // that many titles with one beginning do not start again from 1.
        $next = [];
        foreach ($renamed as [$page, $base]) {
            $n = 1;
            do {
                $suffix  = '-' . $n;
                $length  = strlen($suffix);
                $stem    = self::cut($base, self::MAX_NAME_BYTES - $length);
                $stemKey = self::key($stem);
                $go      = $next[$length][$stemKey] ?? $n;
                $free    = $go === $n && !isset($taken[$stemKey . $suffix]);
                if ($go === $n) {
                    $next[$length][$stemKey] = ++$n;
                } else {
                    $n = $go;
                }
            } while (!$free);
            $taken[$stemKey . $suffix] = true;
            $names[$page->getId()]     = $stem . $suffix;
        }
    }

    /** The name a page title gives when no sibling has it. */
    private static function folderName(string $title): string
    {
        $name = trim(preg_replace('/[<>:"\/\\\\|?*\\x00-\\x1F]/', '-', $title) ?? $title, '. ');

        // Cut first: that can leave the name of a device ("CON" and a long run of spaces).
        $name = self::withoutDeviceName(self::cut($name !== '' ? $name : 'untitled', self::MAX_NAME_BYTES));

        return self::cut($name, self::MAX_NAME_BYTES);
    }

    private static function withoutDeviceName(string $name): string
    {
        return preg_match(self::DEVICE_NAMES, $name) === 1 ? '_' . $name : $name;
    }

    /** Cuts between characters; no dot or space is left at the end (Windows drops them). */
    private static function cut(string $name, int $bytes): string
    {
        return strlen($name) > $bytes ? rtrim(mb_strcut($name, 0, $bytes, 'UTF-8'), '. ') : $name;
    }

    /**
     * What two names are compared by: without case and Unicode form, and the same in every locale. Never written.
     */
    private static function key(string $name): string
    {
        if (!mb_check_encoding($name, 'UTF-8')) {
            return strtolower($name);
        }

        // normalize() fails on invalid UTF-8 only, refused above.
        return (string) Normalizer::normalize(
            mb_convert_case((string) Normalizer::normalize($name, Normalizer::FORM_D), MB_CASE_FOLD, 'UTF-8'),
            Normalizer::FORM_D,
        );
    }

    /**
     * @param list<array{page: WikiPage, children: list<mixed>}> $nodes
     *
     * @return list<WikiPage>
     */
    private static function flatten(array $nodes): array
    {
        $pages = [];
        foreach ($nodes as $node) {
            $pages[] = $node['page'];
            /** @var list<array{page: WikiPage, children: list<mixed>}> $children */
            $children = $node['children'];
            array_push($pages, ...self::flatten($children));
        }

        return $pages;
    }
}
