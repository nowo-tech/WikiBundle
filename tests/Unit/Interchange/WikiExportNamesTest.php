<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Interchange;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Interchange\WikiExportNames;
use Nowo\WikiBundle\Service\WikiPageTreeBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_reverse;
use function array_unique;
use function array_values;
use function ksort;
use function mb_check_encoding;
use function sprintf;
use function str_ends_with;
use function str_repeat;
use function strlen;

/**
 * 2.17.0: the names of the files of an export — one per page, whatever the titles of its siblings.
 */
final class WikiExportNamesTest extends TestCase
{
    private WikiSpace $space;

    /** @var array<string, WikiPage> slug => page */
    private array $pages = [];

    protected function setUp(): void
    {
        $this->space = new WikiSpace('docs', 'Docs', WikiSpaceOwnerScope::Team, 'team-1');
    }

    /**
     * @param array<string, string> $titles slug => title of sibling pages
     * @param array<string, string> $expected slug => name
     */
    #[DataProvider('siblings')]
    public function testSiblingsNeverShareAName(array $titles, array $expected): void
    {
        foreach ($titles as $slug => $title) {
            $this->page($slug, $title);
        }
        ksort($expected);
        self::assertSame($expected, $this->names(), 'at the root');

        // The same under a parent.
        $this->pages = [];
        $parent      = $this->page('parent', 'Parent');
        foreach ($titles as $slug => $title) {
            $this->page($slug, $title, $parent);
        }
        $expected['parent'] = 'Parent';
        ksort($expected);
        self::assertSame($expected, $this->names(), 'under a parent');
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>}> */
    public static function siblings(): iterable
    {
        yield 'one title twice' => [['notes' => 'Notes', 'notes-2' => 'Notes'], ['notes' => 'Notes', 'notes-2' => 'Notes-1']];
        yield 'equal once cleaned' => [['a' => 'A/B', 'b' => 'A:B', 'c' => 'A-B'], ['a' => 'A-B', 'b' => 'A-B-1', 'c' => 'A-B-2']];
        yield 'only the case differs' => [['a' => 'Notes', 'b' => 'NOTES'], ['a' => 'Notes', 'b' => 'NOTES-1']];
        yield 'the case of an accented letter' => [['a' => 'École', 'b' => 'école'], ['a' => 'École', 'b' => 'école-1']];
        yield 'full case folding' => [['a' => 'Straße', 'b' => 'STRASSE'], ['a' => 'Straße', 'b' => 'STRASSE-1']];
        // The bytes of the title are kept: only the comparison is normalised.
        yield 'composed and decomposed' => [['a' => "Caf\u{E9}", 'b' => "Cafe\u{301}"], ['a' => "Caf\u{E9}", 'b' => "Cafe\u{301}-1"]];
        yield 'a real suffix keeps its name' => [['a' => 'Notes', 'b' => 'Notes', 'c' => 'Notes-1'], ['a' => 'Notes', 'c' => 'Notes-1', 'b' => 'Notes-2']];
        yield 'nothing left of the title' => [['a' => '...', 'b' => '. '], ['a' => 'untitled', 'b' => 'untitled-1']];
        yield 'invalid UTF-8' => [['a' => "Bad \xFF", 'b' => "BAD \xFF"], ['a' => "Bad \xFF", 'b' => "BAD \xFF-1"]];
        yield 'names of devices' => [
            ['a' => 'CON', 'b' => 'con.txt', 'c' => 'LPT1', 'd' => 'Console', 'e' => 'com¹', 'f' => 'NUL .tar', 'g' => '_CON'],
            // "_CON" is only the second one to ask for its own name.
            ['a' => '_CON', 'b' => '_con.txt', 'c' => '_LPT1', 'd' => 'Console', 'e' => '_com¹', 'f' => '_NUL .tar', 'g' => '_CON-1'],
        ];
    }

    public function testEachChildStaysUnderItsOwnParent(): void
    {
        $first  = $this->page('notes', 'Notes');
        $second = $this->page('notes-2', 'Notes');
        $this->page('a', 'A', $first);
        $this->page('a-2', 'A', $second);

        // Names are only compared inside one folder.
        self::assertSame(['a' => 'A', 'a-2' => 'A', 'notes' => 'Notes', 'notes-2' => 'Notes-1'], $this->names());
    }

    public function testTheOrderOfThePagesDoesNotMatter(): void
    {
        foreach (['c', 'a', 'b'] as $slug) {
            $this->page($slug, 'Notes');
        }
        $names = $this->names();
        self::assertSame(['a' => 'Notes', 'b' => 'Notes-1', 'c' => 'Notes-2'], $names);

        $this->pages = array_reverse($this->pages, true);
        self::assertSame($names, $this->names());
    }

    public function testLongTitlesAreCutToWhatAFileNameHolds(): void
    {
        // Over the limit of a file system in bytes, not in characters, and equal in all that is left of them.
        for ($i = 10; $i < 22; ++$i) {
            $this->page('p-' . $i, str_repeat('é', 140) . $i);
        }
        $names = array_values($this->names());

        self::assertCount(12, array_unique($names));
        self::assertSame(str_repeat('é', 126), $names[0]);
        self::assertSame(str_repeat('é', 125) . '-9', $names[9]);
        self::assertSame(str_repeat('é', 124) . '-10', $names[10]);
        foreach ($names as $name) {
            self::assertLessThanOrEqual(WikiExportNames::MAX_NAME_BYTES, strlen($name));
            self::assertTrue(mb_check_encoding($name, 'UTF-8'));
        }
    }

    public function testACutLeavesNoDotOrSpaceAtTheEnd(): void
    {
        $this->page('a', str_repeat('x', 250) . ' . tail');
        $this->page('b', str_repeat('y', 248) . '. tail');
        $this->page('c', str_repeat('y', 248) . '. tail');

        self::assertSame(['a' => str_repeat('x', 250), 'b' => str_repeat('y', 248) . '. ta', 'c' => str_repeat('y', 248) . '-1'], $this->names());
    }

    public function testACutThatLeavesTheNameOfADeviceIsTreatedLikeIt(): void
    {
        $this->page('a', 'CON' . str_repeat(' ', 250) . 'x');
        $this->page('b', 'nul' . str_repeat(' ', 250) . 'y');

        self::assertSame(['a' => '_CON', 'b' => '_nul'], $this->names());
    }

    /** The suffixes of a name do not depend on the ones another beginning took. */
    public function testEveryBeginningCountsFromOne(): void
    {
        $short = str_repeat('x', 249);
        for ($i = 10; $i < 22; ++$i) {
            $this->page('a-' . $i, $short . 'yyy' . $i);
        }
        $this->page('b-1', $short);
        $this->page('b-2', $short);
        $names = $this->names();

        self::assertSame([$short . 'y-9', $short . '-10', $short . '-11'], [$names['a-19'], $names['a-20'], $names['a-21']]);
        self::assertSame([$short, $short . '-1'], [$names['b-1'], $names['b-2']]);
    }

    /** Pairs of long titles that differ in their last bytes only: one search for all of them, not one each. */
    public function testManyLongTitlesWithOneBeginningTakeLittleTime(): void
    {
        for ($i = 0; $i < 3000; ++$i) {
            $title = str_repeat('x', 247) . sprintf('%05d', $i);
            $this->page(sprintf('a-%05d', $i), $title);
            $this->page(sprintf('b-%05d', $i), $title);
        }
        $start = hrtime(true);
        $names = $this->names();

        self::assertCount(6000, array_unique($names));
        // Well under a second; one search each took over half a minute.
        self::assertLessThan(15.0, (hrtime(true) - $start) / 1e9);
    }

    public function testASubPageNeverTakesTheFileOfItsParent(): void
    {
        $parent = $this->page('x', 'X');
        $this->page('x-md', 'X.md', $parent);
        $this->page('x-md-2', 'x.MD', $parent);
        $twin = $this->page('x-2', 'X');
        $this->page('x-1-md', 'X-1.md', $twin);
        $this->page('x-md-3', 'X.md', $twin);

        // The file of the second X is X-1.md: the names of its folder follow its final name.
        self::assertSame(['x' => 'X', 'x-1-md' => 'X-1.md-1', 'x-2' => 'X-1', 'x-md' => 'X.md-1', 'x-md-2' => 'x.MD-2', 'x-md-3' => 'X.md'], $this->names());
    }

    public function testOutlineNamesAreTheSlugs(): void
    {
        $parent = $this->page('con', 'Con');
        $this->page('nul', 'Nul', $parent);
        $this->page('console', 'Same');
        $this->page('readme', 'Same');
        $this->page('readme-1', 'Same');

        self::assertSame(['con' => '_con', 'console' => 'console', 'nul' => '_nul', 'readme' => 'readme-2', 'readme-1' => 'readme-1'], $this->names(WikiInterchangeFormat::Outline));
    }

    public function testNothingIsKeptBetweenTwoPlans(): void
    {
        $this->page('a', 'Notes');
        $names       = $this->names();
        $this->pages = [];
        $this->page('b', 'Notes');

        self::assertSame(['a' => 'Notes'], $names);
        self::assertSame(['b' => 'Notes'], $this->names());
    }

    public function testManyEqualTitles(): void
    {
        for ($i = 0; $i < 3000; ++$i) {
            $this->page(sprintf('p-%04d', $i), 'Notes');
        }
        $names = $this->names();

        self::assertCount(3000, array_unique($names));
        self::assertTrue(str_ends_with($names['p-2999'], '-2999'));
    }

    private function page(string $slug, string $title, ?WikiPage $parent = null): WikiPage
    {
        return $this->pages[$slug] = new WikiPage($this->space, $slug, $title, $parent);
    }

    /** @return array<string, string> slug => name, by slug */
    private function names(WikiInterchangeFormat $format = WikiInterchangeFormat::Notion): array
    {
        $slugs = [];
        foreach ($this->pages as $slug => $page) {
            $slugs[$page->getId()] = (string) $slug;
        }
        $names = [];
        foreach (WikiExportNames::plan((new WikiPageTreeBuilder())->build(array_values($this->pages)), $format) as $id => $name) {
            $names[$slugs[$id]] = $name;
        }
        ksort($names);

        return $names;
    }
}
