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
use function str_repeat;
use function sys_get_temp_dir;
use function trim;
use function uniqid;

/**
 * 2.17.0: a Notion export read back gives the same wiki — every page, with its slug, title, text and parent — also when
 * sibling pages share a title and when the format of the archive is detected.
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

    /** An export of 2.16 has no parent in the front matter of its Notion layout: its folders still give the tree. */
    public function testAnOlderNotionExportIsReadAsBefore(): void
    {
        foreach (['Guide/Guide.md' => ['Guide', 'guide'], 'Guide/Set up/Set up.md' => ['Set up', 'set-up'], 'Guide/Set up/First step/First step.md' => ['First step', 'first-step']] as $file => [$title, $slug]) {
            (new Filesystem())->mkdir(dirname($this->dir . '/' . $file));
            file_put_contents($this->dir . '/' . $file, "---\ntitle: '{$title}'\nwiki_slug: {$slug}\nwiki_parent: ''\n---\n\nText of {$slug}\n");
        }
        $target = $this->space('copy');
        $report = $this->importer()->import($target, $this->dir, WikiInterchangeFormat::Notion, $this->author);

        self::assertSame([3, 0], [$report->created, $report->failed]);
        self::assertSame(['first-step' => 'set-up', 'guide' => null, 'set-up' => 'guide'], array_map(static fn (array $page): ?string => $page[1], $this->pagesOf($target)));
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
