<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Integration;

use Doctrine\ORM\EntityManager;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Interchange\WikiDocumentExporter;
use Nowo\WikiBundle\Interchange\WikiDocumentImporter;
use Nowo\WikiBundle\Interchange\WikiDocumentTreeReader;
use Nowo\WikiBundle\Interchange\WikiExportIndexWriter;
use Nowo\WikiBundle\Interchange\WikiFormatDetector;
use Nowo\WikiBundle\Interchange\WikiFrontMatterParser;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRevisionRepository;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Service\WikiPageTreeBuilder;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Util\WikiSlugger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

use function array_map;
use function count;
use function dirname;
use function file_put_contents;
use function ksort;
use function sprintf;
use function str_repeat;
use function sys_get_temp_dir;
use function trim;
use function uniqid;

/**
 * 2.17.0: an export read back gives the same wiki — every page, with its slug, title, text and parent — in both layouts,
 * also when sibling pages share a title, when a page comes before its parent and when the format is detected.
 */
final class WikiExportImportRoundTripTest extends TestCase
{
    private EntityManager $em;

    private TestUserEntity $author;

    private string $dir;

    protected function setUp(): void
    {
        $this->em     = WikiTestDatabase::create();
        $this->author = new TestUserEntity('u-io');
        $this->em->persist($this->author);
        $this->em->flush();
        $this->dir = sys_get_temp_dir() . '/wiki-round-' . uniqid('', true);
        (new Filesystem())->mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        $this->em->getConnection()->close();
    }

    #[DataProvider('formats')]
    public function testAnExportIsReadBackWhole(WikiInterchangeFormat $export, WikiInterchangeFormat $import): void
    {
        $source = $this->wiki([
            'notes'     => ['Notes', null],
            'notes-2'   => ['Notes', null],
            'notes-3'   => ['NOTES', null],
            'a'         => ['A', 'notes'],
            'a-2'       => ['A', 'notes-2'],
            'deep'      => ['Deep: one?', 'a-2'],
            'draft'     => ['[Draft] Notes', null],
            'draft-sub' => ['Sub [1]', 'draft'],
            'long'      => [str_repeat('é', 200), null],
            'long-2'    => [str_repeat('é', 200), null],
            'long-sub'  => ['Under the second', 'long-2'],
            'con'       => ['CON', null],
            'readme'    => ['README.md', null],
            'twin'      => ['Notes.md', 'notes'],
        ]);
        $zip = $this->export($source, $export);

        $target = $this->space('copy');
        $report = $this->importer()->import($target, $zip, $import, $this->author);
        self::assertSame([], $report->failed > 0 ? $report->messages : []);
        self::assertSame(count($this->pagesOf($source)), $report->created);
        self::assertSame($this->pagesOf($source), $this->pagesOf($target));

        // Read back into its own space, it finds every page by its slug.
        $report = $this->importer()->import($source, $zip, $import, $this->author, true);
        self::assertSame([0, 14, 0], [$report->created, $report->updated, $report->failed]);
    }

    /** @return iterable<string, array{WikiInterchangeFormat, WikiInterchangeFormat}> */
    public static function formats(): iterable
    {
        yield 'Notion, as Notion' => [WikiInterchangeFormat::Notion, WikiInterchangeFormat::Notion];
        yield 'Notion, detected' => [WikiInterchangeFormat::Notion, WikiInterchangeFormat::Auto];
        yield 'Outline, as Outline' => [WikiInterchangeFormat::Outline, WikiInterchangeFormat::Outline];
        yield 'Outline, detected' => [WikiInterchangeFormat::Outline, WikiInterchangeFormat::Auto];
    }

    /** The only root folder of the export looks like the folder other tools wrap an export in, and is taken off. */
    #[DataProvider('formats')]
    public function testAWikiUnderOnePageTitledExportKeepsItsTree(WikiInterchangeFormat $export, WikiInterchangeFormat $import): void
    {
        $source = $this->wiki(['export' => ['Export plan', null], 'step' => ['Step', 'export'], 'detail' => ['Detail', 'step']]);
        $target = $this->space('copy');
        $this->importer()->import($target, $this->export($source, $export), $import, $this->author);

        self::assertSame($this->pagesOf($source), $this->pagesOf($target));
    }

    /** A sub-page that is gone comes back under its parent, not at the top level. */
    #[DataProvider('formats')]
    public function testAMissingSubPageComesBackUnderItsParent(WikiInterchangeFormat $export, WikiInterchangeFormat $import): void
    {
        $source = $this->wiki(['guide' => ['Guide', null], 'set-up' => ['Set up', 'guide']]);
        $zip    = $this->export($source, $export);
        $before = $this->pagesOf($source);
        $this->em->getConnection()->executeStatement('UPDATE wiki_pages SET current_revision_id = NULL WHERE slug = ?', ['set-up']);
        $this->em->getConnection()->executeStatement('DELETE FROM wiki_page_revisions WHERE page_id = (SELECT id FROM wiki_pages WHERE slug = ?)', ['set-up']);
        $this->em->getConnection()->executeStatement('DELETE FROM wiki_pages WHERE slug = ?', ['set-up']);
        $this->em->clear();
        $source = $this->em->find(WikiSpace::class, $source->getId());
        self::assertInstanceOf(WikiSpace::class, $source);
        $author = $this->em->find(TestUserEntity::class, 'u-io');
        self::assertInstanceOf(TestUserEntity::class, $author);

        $report = $this->importer()->import($source, $zip, $import, $author);

        self::assertSame(1, $report->created);
        self::assertSame($before, $this->pagesOf($source));
    }

    /** The folder of the sub-page has the name of the slug above it. */
    #[DataProvider('formats')]
    public function testASubPageTitledLikeTheSlugOfItsParentKeepsItsOwnSubPages(WikiInterchangeFormat $export, WikiInterchangeFormat $import): void
    {
        $source = $this->wiki(['setup' => ['setup', null], 'setup-2' => ['setup', 'setup'], 'deep' => ['Deep', 'setup-2']]);
        $target = $this->space('copy');
        $this->importer()->import($target, $this->export($source, $export), $import, $this->author);

        self::assertSame($this->pagesOf($source), $this->pagesOf($target));
    }

    /**
     * An export of 2.16 has no parent in the front matter of its Notion layout: its folders give the tree, for a new wiki
     * and for a sub-page that is missing from an existing one.
     */
    #[DataProvider('olderNotionImports')]
    public function testAnOlderNotionExportKeepsItsTree(WikiInterchangeFormat $import): void
    {
        $files = ['README.md' => WikiExportIndexWriter::MARKER . "\n\n# Source\n"];
        foreach (['Guide/Guide.md' => ['Guide', 'guide'], 'Guide/Set up/Set up.md' => ['Set up', 'set-up'], 'Guide/Set up/First step/First step.md' => ['First step', 'first-step']] as $file => [$title, $slug]) {
            $files[$file] = "---\ntitle: '{$title}'\nwiki_slug: {$slug}\nwiki_parent: ''\n---\n\nText of {$slug}\n";
        }
        $this->files($files);
        $target = $this->space('copy');
        $report = $this->importer()->import($target, $this->dir, $import, $this->author);

        self::assertSame([3, 0], [$report->created, $report->failed]);
        self::assertSame(['first-step' => 'set-up', 'guide' => null, 'set-up' => 'guide'], $this->parentsOf($target));

        $partial = $this->space('partial');
        $this->pages()->create($partial, 'Guide', 'Text', $this->author, null, 'guide', WikiPageRevision::FORMAT_MARKDOWN);
        $report = $this->importer()->import($partial, $this->dir, $import, $this->author);
        self::assertSame([2, 0], [$report->created, $report->failed]);
        self::assertSame(['first-step' => 'set-up', 'guide' => null, 'set-up' => 'guide'], $this->parentsOf($partial));
    }

    /** @return iterable<string, array{WikiInterchangeFormat}> */
    public static function olderNotionImports(): iterable
    {
        yield 'as Notion' => [WikiInterchangeFormat::Notion];
        yield 'detected' => [WikiInterchangeFormat::Auto];
    }

    /**
     * Three levels, each before the one above it; everybody's import and the one of a person who may read no page yet.
     *
     * @param array<string, true>|null $readable
     */
    #[DataProvider('imports')]
    public function testDocumentsMayComeBeforeTheirParent(?array $readable): void
    {
        $this->files([
            'a-leaf.md' => self::document('a-leaf', 'm-mid'),
            'm-mid.md'  => self::document('m-mid', 'z-top'),
            'z-top.md'  => self::document('z-top'),
        ]);
        $target = $this->space('copy');
        $dry    = $this->importer()->import($target, $this->dir, WikiInterchangeFormat::Auto, $this->author, dryRun: true, readablePageIds: $readable);
        self::assertSame([3, 0, []], [$dry->created, $dry->failed, $dry->messages]);
        self::assertSame([], $this->pagesOf($target));

        $report = $this->importer()->import($target, $this->dir, WikiInterchangeFormat::Auto, $this->author, readablePageIds: $readable);
        self::assertSame([3, 0, []], [$report->created, $report->failed, $report->messages]);
        self::assertSame(['a-leaf' => 'm-mid', 'm-mid' => 'z-top', 'z-top' => null], $this->parentsOf($target));
    }

    /** @return iterable<string, array{array<string, true>|null}> */
    public static function imports(): iterable
    {
        yield 'every page' => [null];
        yield 'only readable pages' => [[]];
    }

    public function testExistingPagesAreUpdatedWhereTheyAre(): void
    {
        $space = $this->space('copy');
        $home  = $this->pages()->create($space, 'Home', 'Old', $this->author, null, 'home', WikiPageRevision::FORMAT_MARKDOWN);
        $this->pages()->create($space, 'Middle', 'Old', $this->author, $home, 'm-mid', WikiPageRevision::FORMAT_MARKDOWN);
        $this->files([
            'a-leaf.md' => self::document('a-leaf', 'm-mid'),
            'm-mid.md'  => self::document('m-mid', 'z-top'),
            'z-top.md'  => self::document('z-top'),
        ]);
        $report = $this->importer()->import($space, $this->dir, WikiInterchangeFormat::Outline, $this->author, true);

        self::assertSame([2, 1, 0], [$report->created, $report->updated, $report->failed]);
        self::assertSame(['a-leaf' => 'm-mid', 'home' => null, 'm-mid' => 'home', 'z-top' => null], $this->parentsOf($space));
        self::assertSame('Text of m-mid', $this->pagesOf($space)['m-mid'][2]);
    }

    /** Only a document that comes before its parent moves: right behind the parent, next to its siblings. */
    public function testTheOtherDocumentsKeepTheirOrder(): void
    {
        $space = $this->space('copy');
        $files = [];
        foreach (['a' => null, 'b' => 'x', 'c' => 'b', 'd' => 'x', 'e' => 'a', 'x' => null, 'y' => 'x', 'z' => null] as $slug => $parent) {
            $this->pages()->create($space, $slug, 'Text', $this->author, null, $slug, WikiPageRevision::FORMAT_MARKDOWN);
            $files[$slug . '.md'] = self::document($slug, $parent);
        }
        $this->files($files);
        $report = $this->importer()->import($space, $this->dir, WikiInterchangeFormat::Outline, $this->author);

        self::assertSame(array_map(static fn (string $slug): string => 'Skipped existing page "' . $slug . '".', ['a', 'e', 'x', 'b', 'c', 'd', 'y', 'z']), $report->messages);
    }

    /** A cycle has no first page: the first document is treated like one whose parent is missing. */
    public function testACycleOfParentsLosesNoDocument(): void
    {
        $this->files([
            '0-under.md' => self::document('0-under', 'b'),
            'a.md'       => self::document('a', 'c'),
            'b.md'       => self::document('b', 'a'),
            'c.md'       => self::document('c', 'b'),
            'self.md'    => self::document('self', 'self'),
        ]);
        $all    = $this->space('all');
        $report = $this->importer()->import($all, $this->dir, WikiInterchangeFormat::Outline, $this->author);
        self::assertSame([5, 0], [$report->created, $report->failed]);
        self::assertSame(['0-under' => 'b', 'a' => null, 'b' => 'a', 'c' => 'b', 'self' => null], $this->parentsOf($all));

        $own    = $this->space('own');
        $report = $this->importer()->import($own, $this->dir, WikiInterchangeFormat::Outline, $this->author, readablePageIds: []);
        self::assertSame([0, 5], [$report->created, $report->failed]);
        self::assertSame([
            'a: Parent "c" is not available.',
            'b: Parent "a" is not available.',
            '0-under: Parent "b" is not available.',
            'c: Parent "b" is not available.',
            'self: Parent "self" is not available.',
        ], $report->messages);
    }

    /** The report is the same whether the parent exists and may not be read, or does not exist. */
    public function testAParentThatMayNotBeReadReadsLikeAMissingOne(): void
    {
        $this->files([
            'a-one.md'   => self::document('a-one', 'secret'),
            'b-two.md'   => self::document('b-two', 'a-one'),
            'c-three.md' => self::document('c-three', 'z-top'),
            'z-top.md'   => self::document('z-top'),
        ]);
        $reports = [];
        foreach (['with', 'without'] as $name) {
            $space = $this->space($name);
            if ($name === 'with') {
                $this->pages()->create($space, 'Secret', 'Text', $this->author, null, 'secret', WikiPageRevision::FORMAT_MARKDOWN);
            }
            $report         = $this->importer()->import($space, $this->dir, WikiInterchangeFormat::Outline, $this->author, readablePageIds: []);
            $reports[$name] = [$report->created, $report->failed, $report->messages];
        }

        self::assertSame([2, 2, ['a-one: Parent "secret" is not available.', 'b-two: Parent "a-one" is not available.']], $reports['with']);
        self::assertSame($reports['with'], $reports['without']);
    }

    /**
     * A sub-page goes with the document of its folder: refused, so are the pages under it. The slug of the parent is taken
     * by a page that may not be read or by an archived one, or its title gives none.
     */
    #[DataProvider('failedParents')]
    public function testThePagesUnderARefusedDocumentAreRefusedToo(string $title, string $slug, ?bool $archived, string $name, string $reason): void
    {
        $older = static fn (string $title, string $slug): string => "---\ntitle: '{$title}'\n" . ($slug !== '' ? "wiki_slug: {$slug}\n" : '') . "wiki_parent: ''\n---\nText";
        $this->files([
            "{$title}/{$title}.md"             => $older($title, $slug),
            "{$title}/Budget/Budget.md"        => $older('Budget', 'budget'),
            "{$title}/Budget/Detail/Detail.md" => $older('Detail', 'detail'),
            'Other/Other.md'                   => $older('Other', 'other'),
            'Folder only/Inside/Inside.md'     => $older('Inside', 'inside'),
        ]);
        foreach ([true, false] as $dryRun) {
            $space = $this->space($dryRun ? 'dry' : 'own');
            $this->taken($space, $slug, $archived);
            $report = $this->importer()->import($space, $this->dir, WikiInterchangeFormat::Notion, $this->author, true, $dryRun, []);
            self::assertSame([2, 3], [$report->created, $report->failed]);
            self::assertSame([
                $title . ': ' . $reason,
                $title . '/Budget: Parent "' . $name . '" is not available.',
                $title . '/Budget/Detail: Parent "budget" is not available.',
            ], $report->messages);
        }

        // The command puts the page at the top level, as before, and says so; the pages under it stay there.
        if ($archived !== false) {
            $all = $this->space('all');
            $this->taken($all, $slug, $archived);
            $report = $this->importer()->import($all, $this->dir, WikiInterchangeFormat::Notion, $this->author);
            self::assertSame([4, 1], [$report->created, $report->failed]);
            self::assertSame([$title . ': ' . $reason, $title . '/Budget: Parent "' . $name . '" is not available; imported at the top level.'], $report->messages);
            self::assertSame(['budget' => null, 'detail' => 'budget', 'inside' => null, 'other' => null], $this->parentsOf($all));
        }
    }

    /** @return iterable<string, array{string, string, bool|null, string, string}> */
    public static function failedParents(): iterable
    {
        yield 'may not be read' => ['Guide', 'guide', false, 'guide', 'Slug "guide" is not available.'];
        yield 'archived' => ['Guide', 'guide', true, 'guide', 'Slug "guide" is not available.'];
        yield 'no slug' => ['Привет', '', null, 'Привет', 'Slug cannot be empty.'];
    }

    /** The command also names a refused parent that the front matter gives. */
    public function testTheCommandReportsASubPageWhoseParentWasRefused(): void
    {
        $this->files(['a-sub.md' => self::document('a-sub', 'guide'), 'b-lost.md' => self::document('b-lost', 'nowhere'), 'guide.md' => self::document('guide')]);
        $space = $this->space('all');
        $this->taken($space, 'guide', true);
        $report = $this->importer()->import($space, $this->dir, WikiInterchangeFormat::Outline, $this->author);

        self::assertSame(['guide: Slug "guide" is not available.', 'a-sub: Parent "guide" is not available; imported at the top level.'], $report->messages);
        self::assertSame([2, 1], [$report->created, $report->failed]);
        self::assertSame(['a-sub' => null, 'b-lost' => null], $this->parentsOf($space));
    }

    /** A page that has the slug: archived, not archived, or none for null. */
    private function taken(WikiSpace $space, string $slug, ?bool $archived): void
    {
        if ($archived === null) {
            return;
        }
        $page = $this->pages()->create($space, 'Taken', 'Text', $this->author, null, $slug, WikiPageRevision::FORMAT_MARKDOWN);
        if ($archived) {
            $this->pages()->archive($page);
        }
    }

    /** Two documents with one slug are one page: the first one makes it, wherever its parent is. */
    public function testDocumentsWithOneSlugKeepTheirOrder(): void
    {
        $this->files([
            'a.md' => "---\ntitle: First\nwiki_slug: twin\nwiki_parent: z-top\n---\nFirst text",
            'b.md' => "---\ntitle: Second\nwiki_slug: twin\n---\nSecond text",
            'c.md' => self::document('c', 'twin'),
            'z.md' => self::document('z-top'),
        ]);
        $target = $this->space('copy');
        $report = $this->importer()->import($target, $this->dir, WikiInterchangeFormat::Outline, $this->author);

        self::assertSame([3, 1], [$report->created, $report->skipped]);
        self::assertSame(['c' => 'twin', 'twin' => 'z-top', 'z-top' => null], $this->parentsOf($target));
        self::assertSame(['First', 'z-top', 'First text'], $this->pagesOf($target)['twin']);
    }

    /** A page made under another slug, because its own is taken, is not the page a `wiki_parent` asks for. */
    public function testASubPageOfARenamedPageIsTreatedLikeOneWithoutItsParent(): void
    {
        $this->files(['a-sub.md' => self::document('a-sub', 'notes'), 'notes.md' => "---\ntitle: Notes\n---\nText"]);
        foreach (['all' => null, 'own' => []] as $name => $readable) {
            $space = $this->space($name);
            $taken = $this->pages()->create($space, 'Notes', 'Text', $this->author, null, 'notes', WikiPageRevision::FORMAT_MARKDOWN);
            $this->pages()->archive($taken);
            $report = $this->importer()->import($space, $this->dir, WikiInterchangeFormat::Outline, $this->author, readablePageIds: $readable);
            if ($readable === null) {
                self::assertSame(['a-sub' => null, 'notes-2' => null], $this->parentsOf($space));
            } else {
                self::assertSame(['a-sub: Parent "notes" is not available.'], $report->messages);
                self::assertSame(['notes-2' => null], $this->parentsOf($space));
            }
        }
    }

    /** The folder gives the parent first: a page that waits for its own parent takes its folder along. */
    public function testThePagesOfAFolderFollowThePageOfTheFolder(): void
    {
        $this->files([
            'A/A.md'           => self::document('a', 'z'),
            'A/Sub/Sub.md'     => self::document('sub'),
            'A/Sub/Low/Low.md' => self::document('low', 'z'),
            'Z/Z.md'           => self::document('z'),
        ]);
        $target = $this->space('copy');
        $this->importer()->import($target, $this->dir, WikiInterchangeFormat::Notion, $this->author);

        self::assertSame(['a' => 'z', 'low' => 'sub', 'sub' => 'a', 'z' => null], $this->parentsOf($target));
    }

    public function testALongChainInReverseOrderAndATitleWithoutASlug(): void
    {
        $files = ['zz.md' => "---\ntitle: '???'\nwiki_parent: p0000\n---\nText"];
        for ($i = 0; $i < 1500; ++$i) {
            $files[sprintf('p%04d.md', $i)] = self::document(sprintf('p%04d', $i), $i < 1499 ? sprintf('p%04d', $i + 1) : null);
        }
        $this->files($files);
        $report = $this->importer()->import($this->space('copy'), $this->dir, WikiInterchangeFormat::Outline, $this->author, dryRun: true, readablePageIds: []);

        self::assertSame([1500, 1, ['zz: Slug cannot be empty.']], [$report->created, $report->failed, $report->messages]);
    }

    private static function document(string $slug, ?string $parent = null): string
    {
        return "---\ntitle: {$slug}\nwiki_slug: {$slug}\nwiki_parent: '{$parent}'\n---\n\nText of {$slug}\n";
    }

    /** @param array<string, string> $files path in the source directory => content */
    private function files(array $files): void
    {
        foreach ($files as $file => $content) {
            (new Filesystem())->mkdir(dirname($this->dir . '/' . $file));
            file_put_contents($this->dir . '/' . $file, $content);
        }
    }

    /** @return array<string, string|null> slug => slug of the parent */
    private function parentsOf(WikiSpace $space): array
    {
        return array_map(static fn (array $page): ?string => $page[1], $this->pagesOf($space));
    }

    /**
     * @param array<string, array{string, string|null}> $pages slug => title and slug of the parent
     */
    private function wiki(array $pages): WikiSpace
    {
        $space = $this->space('source');
        $made  = [];
        foreach ($pages as $slug => [$title, $parent]) {
            $made[$slug] = $this->pages()->create($space, $title, 'Text of ' . $slug, $this->author, $parent !== null ? $made[$parent] : null, $slug, WikiPageRevision::FORMAT_MARKDOWN);
        }

        return $space;
    }

    private function space(string $slug): WikiSpace
    {
        $space = new WikiSpace($slug, $slug, WikiSpaceOwnerScope::Team, 'team-1');
        $this->em->persist($space);
        $this->em->flush();

        return $space;
    }

    /** The archive of the export, outside the exported directory. */
    private function export(WikiSpace $space, WikiInterchangeFormat $format): string
    {
        (new WikiDocumentExporter(new DoctrineOrmWikiPageRepository($this->em), new WikiPageTreeBuilder(), new WikiMarkdownConverter(), new WikiFrontMatterParser()))
            ->export($space, $this->dir . '/export', $format);
        (new WikiArchiveHelper())->createZipFromDirectory($this->dir . '/export', $this->dir . '/export.zip');

        return $this->dir . '/export.zip';
    }

    /** @return array<string, array{string, string|null, string}> slug => title, slug of the parent and text */
    private function pagesOf(WikiSpace $space): array
    {
        $pages = [];
        foreach ((new DoctrineOrmWikiPageRepository($this->em))->findActiveBySpace($space) as $page) {
            self::assertInstanceOf(WikiPage::class, $page);
            $pages[$page->getSlug()] = [$page->getTitle(), $page->getParent()?->getSlug(), trim((string) $page->getCurrentRevision()?->getContentMarkdown())];
        }
        ksort($pages);

        return $pages;
    }

    private function pages(): WikiPageService
    {
        return new WikiPageService(new DoctrineOrmWikiPageRepository($this->em), new DoctrineOrmWikiPageRevisionRepository($this->em), new WikiSlugger(), new WikiHtmlSanitizer(), new EventDispatcher(), runner: new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0));
    }

    private function importer(): WikiDocumentImporter
    {
        $parser = new WikiFrontMatterParser();

        return new WikiDocumentImporter(new WikiArchiveHelper(), new WikiFormatDetector($parser), new WikiDocumentTreeReader($parser), new WikiMarkdownConverter(), new DoctrineOrmWikiPageRepository($this->em), $this->pages(), new WikiSlugger(), null, 'markdown');
    }
}
