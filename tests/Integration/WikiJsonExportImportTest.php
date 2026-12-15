<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Integration;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\WikiBundle\Attachment\ConfiguredWikiAttachmentLimitsProvider;
use Nowo\WikiBundle\Attachment\LocalWikiAttachmentStorage;
use Nowo\WikiBundle\Attachment\NullWikiAttachmentScanner;
use Nowo\WikiBundle\Attachment\WikiAttachmentReferenceFilter;
use Nowo\WikiBundle\Attachment\WikiAttachmentScannerInterface;
use Nowo\WikiBundle\Attachment\WikiAttachmentService;
use Nowo\WikiBundle\Attachment\WikiAttachmentStorageInterface;
use Nowo\WikiBundle\Dto\WikiImportReport;
use Nowo\WikiBundle\Entity\WikiAttachment;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiInterchangeFormat;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Interchange\Json\WikiImportUrls;
use Nowo\WikiBundle\Interchange\Json\WikiJsonExportImporter;
use Nowo\WikiBundle\Interchange\Json\WikiJsonExportReader;
use Nowo\WikiBundle\Interchange\Json\WikiProseMirrorMarkdownWriter;
use Nowo\WikiBundle\Interchange\WikiArchiveHelper;
use Nowo\WikiBundle\Interchange\WikiDocumentImporter;
use Nowo\WikiBundle\Interchange\WikiDocumentTreeReader;
use Nowo\WikiBundle\Interchange\WikiFormatDetector;
use Nowo\WikiBundle\Interchange\WikiFrontMatterParser;
use Nowo\WikiBundle\Interchange\WikiInterchangeException;
use Nowo\WikiBundle\Interchange\WikiMarkdownConverter;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiAttachmentRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRevisionRepository;
use Nowo\WikiBundle\Repository\WikiPageRepositoryInterface;
use Nowo\WikiBundle\Repository\WikiPageRevisionRepositoryInterface;
use Nowo\WikiBundle\Security\WikiHtmlSanitizer;
use Nowo\WikiBundle\Service\WikiPageService;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use Nowo\WikiBundle\Util\WikiSlugger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use ZipArchive;

use function base64_decode;
use function count;
use function file_put_contents;
use function json_encode;
use function sys_get_temp_dir;
use function uniqid;

use const JSON_THROW_ON_ERROR;

/**
 * 2.11.0: the JSON outline import end to end on a real schema — pages in tree order, links rewritten, images stored as
 * attachments of their page (same access as the page), hostile archives refused, re-import idempotent.
 */
final class WikiJsonExportImportTest extends TestCase
{
    /** A 1×1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private const IMAGE_ID = '11111111-2222-4333-8444-555555555555';

    private const PDF_ID = '11111111-2222-4333-8444-666666666666';

    private EntityManager $em;

    private TestUserEntity $author;

    private string $dir;

    protected function setUp(): void
    {
        $this->em     = WikiTestDatabase::create();
        $this->author = new TestUserEntity('u-json');
        $this->em->persist($this->author);
        $this->em->flush();
        $this->dir = sys_get_temp_dir() . '/wiki-json-' . uniqid('', true);
        (new Filesystem())->mkdir([$this->dir . '/src', $this->dir . '/storage']);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        $this->em->getConnection()->close();
    }

    public function testImportsTheTreeLinksAndImagesAndIsIdempotent(): void
    {
        $space = $this->space('docs');
        $zip   = $this->export($this->sampleDocuments(), [
            self::IMAGE_ID => ['id' => self::IMAGE_ID, 'documentId' => 'child', 'contentType' => 'image/png', 'name' => 'logo.png', 'size' => 70, 'key' => 'uploads/u1/' . self::IMAGE_ID . '/logo.png'],
            'unused'       => ['id' => 'unused', 'name' => 'unused.png', 'key' => 'uploads/u1/unused/unused.png'],
        ], [
            'uploads/u1/' . self::IMAGE_ID . '/logo.png' => base64_decode(self::PNG, true),
            'uploads/u1/unused/unused.png'               => base64_decode(self::PNG, true),
        ]);

        $report = $this->importer()->import($space, $zip, WikiInterchangeFormat::Auto, $this->author);

        self::assertSame(3, $report->created, implode("\n", $report->messages));
        self::assertSame(0, $report->failed);
        self::assertSame(1, $report->attachmentsImported);
        self::assertSame(0, $report->attachmentsSkipped);

        $child  = $this->page($space, 'child-page');
        $parent = $this->page($space, 'parent');
        self::assertSame($parent->getId(), $child->getParent()?->getId());
        self::assertNull($parent->getParent());
        // The second page titled "Child page" (a sibling of the first) gets a suffix.
        self::assertSame($parent->getId(), $this->page($space, 'child-page-2')->getParent()?->getId());

        $attachments = $this->em->getRepository(WikiAttachment::class)->findAll();
        self::assertCount(1, $attachments, 'the unreferenced file is ignored');
        self::assertSame($child->getId(), $attachments[0]->getPage()->getId());
        self::assertSame('image/png', $attachments[0]->getMimeType());

        $html = (string) $child->getCurrentRevision()?->getContentHtml();
        self::assertStringContainsString('<img src="/wiki/docs/attachments/' . $attachments[0]->getId() . '"', $html);
        self::assertStringContainsString('<a href="/wiki/docs/pages/parent">the parent</a>', $html);
        self::assertSame(2, $child->getCurrentRevision()?->getRevisionNumber(), 'the text, then the text with its image');
        $parentHtml = (string) $parent->getCurrentRevision()?->getContentHtml();
        self::assertStringContainsString('<strong>Bold</strong>', $parentHtml);
        self::assertStringContainsString('<a href="/wiki/docs/pages/child-page">', $parentHtml, 'a link to a page imported later');
        self::assertStringNotContainsString('<script', $parentHtml);
        self::assertSame(1, $parent->getCurrentRevision()?->getRevisionNumber());

        // Imported again: every page exists, nothing is written.
        $again = $this->importer()->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author);
        self::assertSame([0, 0, 3, 0], [$again->created, $again->updated, $again->skipped, $again->failed]);
        self::assertCount(1, $this->em->getRepository(WikiAttachment::class)->findAll());

        // With "update existing": one revision per page, the image found again instead of stored twice.
        $updated = $this->importer()->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author, true);
        self::assertSame([0, 3, 0, 0], [$updated->created, $updated->updated, $updated->skipped, $updated->failed]);
        self::assertSame(1, $updated->attachmentsImported);
        self::assertCount(1, $this->em->getRepository(WikiAttachment::class)->findAll());
        $this->em->clear();
        self::assertSame(3, $this->page($space, 'child-page')->getCurrentRevision()?->getRevisionNumber());
        self::assertStringContainsString('/attachments/' . $attachments[0]->getId(), $this->page($space, 'child-page')->getCurrentRevision()?->getContentHtml());
    }

    public function testStoresMarkdownForMarkdownEditors(): void
    {
        $space = $this->space('md');
        $zip   = $this->export($this->sampleDocuments(), []);
        $dry   = $this->importer(editorType: 'markdown')->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author, false, true);
        self::assertSame([3, 0, 1], [$dry->created, $dry->attachmentsImported, $dry->attachmentsSkipped]);
        self::assertSame(['child-page: 1 attachment(s) missing from the export, skipped.'], $dry->messages);

        $report = $this->importer(editorType: 'markdown')->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author);

        self::assertSame(3, $report->created);
        // The image points at an attachment the export lacks: its alt text stays.
        self::assertSame(1, $report->attachmentsSkipped);
        $revision = $this->page($space, 'parent')->getCurrentRevision();
        self::assertSame(WikiPageRevision::FORMAT_MARKDOWN, $revision?->getFormat());
        self::assertStringContainsString('**Bold**', (string) $revision?->getContentMarkdown());
    }

    public function testDryRunWritesNothing(): void
    {
        $space = $this->space('dry');
        $zip   = $this->export($this->sampleDocuments(), [
            self::IMAGE_ID => ['id' => self::IMAGE_ID, 'name' => 'logo.png', 'key' => 'uploads/u1/' . self::IMAGE_ID . '/logo.png'],
        ], ['uploads/u1/' . self::IMAGE_ID . '/logo.png' => base64_decode(self::PNG, true)]);

        $report = $this->importer()->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author, false, true);

        self::assertSame([3, 1], [$report->created, $report->attachmentsImported]);
        self::assertSame([], $this->em->getRepository(WikiPage::class)->findAll());
        self::assertSame([], $this->em->getRepository(WikiAttachment::class)->findAll());

        $disabled = $this->importer(attachments: false)->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author, false, true);
        self::assertSame([0, 1], [$disabled->attachmentsImported, $disabled->attachmentsSkipped]);
    }

    public function testRefusedAndMissingAttachmentsAreReportedAndThePageKept(): void
    {
        $space     = $this->space('refused');
        $documents = [
            'doc' => $this->document('doc', 'Files', null, [
                $this->paragraph([['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=' . self::IMAGE_ID, 'alt' => 'evil']]]),
                ['type' => 'attachment', 'attrs' => ['href' => '/api/attachments.redirect?id=' . self::PDF_ID, 'title' => 'spec.pdf']],
                $this->paragraph([['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=11111111-2222-4333-8444-777777777777']]]),
                $this->paragraph([['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=11111111-2222-4333-8444-888888888888']]]),
            ]),
        ];
        $zip = $this->export($documents, [
            // An SVG with a script, named .png: type sniffing refuses it.
            self::IMAGE_ID => ['id' => self::IMAGE_ID, 'name' => 'evil.png', 'key' => 'uploads/u1/evil.png'],
            self::PDF_ID   => ['id' => self::PDF_ID, 'name' => 'spec.pdf', 'key' => 'uploads/u1/spec.pdf'],
            // A key that leaves the export, and one whose file is not there.
            '11111111-2222-4333-8444-777777777777' => ['id' => '11111111-2222-4333-8444-777777777777', 'name' => 'x.png', 'key' => 'uploads/../metadata.json'],
            '11111111-2222-4333-8444-888888888888' => ['id' => '11111111-2222-4333-8444-888888888888', 'name' => 'y.png', 'key' => 'uploads/u1/missing.png'],
        ], [
            'uploads/u1/evil.png' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'uploads/u1/spec.pdf' => "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n",
        ]);

        $report = $this->importer(scanner: new class implements WikiAttachmentScannerInterface {
            public function scan(string $path, string $mimeType, string $originalName): ?string
            {
                return $mimeType === 'application/pdf' ? 'infected' : null;
            }
        })->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author);

        self::assertSame([1, 0, 0, 4], [$report->created, $report->failed, $report->attachmentsImported, $report->attachmentsSkipped]);
        self::assertContains('files: attachment "evil.png" refused (type_mismatch).', $report->messages);
        self::assertContains('files: attachment "spec.pdf" refused (scanner_rejected).', $report->messages);
        self::assertContains('files: 2 attachment(s) missing from the export, skipped.', $report->messages);
        self::assertSame([], $this->em->getRepository(WikiAttachment::class)->findAll());
        $page = $this->page($space, 'files');
        self::assertSame(1, $page->getCurrentRevision()?->getRevisionNumber());
        self::assertStringContainsString('evil', $page->getCurrentRevision()?->getContentHtml());
        self::assertStringNotContainsString('<img', $page->getCurrentRevision()?->getContentHtml());
    }

    public function testAttachmentsOffSkipsTheFiles(): void
    {
        $space  = $this->space('off');
        $zip    = $this->export($this->sampleDocuments(), [self::IMAGE_ID => ['id' => self::IMAGE_ID, 'name' => 'logo.png', 'key' => 'uploads/a/logo.png']], ['uploads/a/logo.png' => base64_decode(self::PNG, true)]);
        $report = $this->importer(attachments: false)->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author);

        self::assertSame([3, 0, 1], [$report->created, $report->attachmentsImported, $report->attachmentsSkipped]);
        self::assertContains('child-page: 1 attachment(s) skipped: attachments are not enabled.', $report->messages);
    }

    public function testHierarchyEdgeCases(): void
    {
        $space = $this->space('tree');
        // A child listed before its parent, a parent cycle, a missing parent, a hidden slug, a failed parent.
        $documents = [
            'kid'  => $this->document('kid', 'Kid', 'root', [$this->paragraph([['type' => 'text', 'text' => 'k']])]),
            'root' => $this->document('root', 'Root', null, []),
            'a'    => $this->document('a', 'Cycle A', 'b', []),
            'b'    => $this->document('b', 'Cycle B', 'a', []),
            'lost' => $this->document('lost', 'Lost', 'nowhere', []),
            'priv' => $this->document('priv', 'Secret', null, []),
            'heir' => $this->document('heir', 'Heir', 'priv', []),
            'emo'  => $this->document('emo', '🚀', null, []),
        ];
        $secret = $this->pages()->create($space, 'Secret', 'hidden', $this->author, null, 'secret');

        $report = $this->importer()->import($space, $this->export($documents, []), WikiInterchangeFormat::OutlineJson, $this->author, false, false, [$secret->getId() . '-other' => true]);

        self::assertSame(6, $report->created, implode("\n", $report->messages));
        self::assertSame(2, $report->failed);
        self::assertSame('root', $this->page($space, 'kid')->getParent()?->getSlug());
        self::assertSame('cycle-a', $this->page($space, 'cycle-b')->getParent()?->getSlug());
        self::assertNull($this->page($space, 'cycle-a')->getParent());
        self::assertNull($this->page($space, 'lost')->getParent());
        self::assertNull($this->page($space, 'page')->getParent(), 'a title without letters gets the slug "page"');
        self::assertContains('Cycle A: its parents form a cycle; imported at the top level.', $report->messages);
        self::assertContains('Lost: its parent is not in the export; imported at the top level.', $report->messages);
        self::assertContains('Secret: No slug is available for this title.', $report->messages);
        self::assertContains('Heir: Parent document "Secret" was not imported.', $report->messages);
    }

    public function testCountsTheDocumentsForTheQuotaCheck(): void
    {
        $zip = $this->export($this->sampleDocuments(), []);

        self::assertSame(3, $this->importer()->countDocuments($zip, WikiInterchangeFormat::Auto));
        self::assertSame(3, $this->importer()->countDocuments($zip, WikiInterchangeFormat::OutlineJson));
    }

    public function testImportsADirectorySource(): void
    {
        $space = $this->space('dir');
        $root  = $this->dir . '/plain';
        (new Filesystem())->mkdir($root . '/uploads/u');
        file_put_contents($root . '/metadata.json', '{"exportVersion": 1}');
        file_put_contents($root . '/Docs.json', json_encode(['collection' => ['name' => 'Docs'], 'documents' => $this->sampleDocuments(), 'attachments' => [
            self::IMAGE_ID => ['id' => self::IMAGE_ID, 'name' => 'logo.png', 'key' => 'uploads/u/logo.png'],
        ]], JSON_THROW_ON_ERROR));
        file_put_contents($root . '/uploads/u/logo.png', base64_decode(self::PNG, true));

        $report = $this->importer()->import($space, $root, WikiInterchangeFormat::Auto, $this->author);

        self::assertSame([3, 1], [$report->created, $report->attachmentsImported]);
        self::assertDirectoryExists($root, 'a directory source is never removed');
    }

    public function testRefusesTheJsonFormatWithoutTheJsonImporter(): void
    {
        $importer = new WikiDocumentImporter(new WikiArchiveHelper(), new WikiFormatDetector(new WikiFrontMatterParser()), new WikiDocumentTreeReader(new WikiFrontMatterParser()), new WikiMarkdownConverter(), new DoctrineOrmWikiPageRepository($this->em), $this->pages(), new WikiSlugger());
        $zip      = $this->export($this->sampleDocuments(), []);

        // Auto falls back to the Markdown layouts: the archive holds no Markdown.
        $report = $importer->import($this->space('none'), $zip, WikiInterchangeFormat::Auto, $this->author);
        self::assertSame(['No Markdown documents found in import source.'], $report->messages);

        $this->expectException(WikiInterchangeException::class);
        $this->expectExceptionMessage('The JSON outline import is not available.');
        $importer->import($this->space('none2'), $zip, WikiInterchangeFormat::OutlineJson, $this->author);
    }

    public function testRefusesHostileArchives(): void
    {
        $space    = $this->space('hostile');
        $importer = $this->importer();
        $refused  = [];
        foreach ([
            'traversal' => ['../evil.json' => '{}'],
            'absolute'  => ['/etc/evil.json' => '{}'],
            'nested'    => [str_repeat('d/', 70) . 'x.png' => 'x'],
        ] as $case => $entries) {
            $zip = $this->rawZip($case, ['metadata.json' => '{}', 'C.json' => '{"documents": {}}'] + $entries);

            try {
                $importer->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author);
                $refused[$case] = false;
            } catch (WikiInterchangeException) {
                $refused[$case] = true;
            }
        }
        self::assertSame(['traversal' => true, 'absolute' => true, 'nested' => true], $refused);

        // A JSON file over the limit, and JSON nested deeper than the decoder allows.
        $small = new WikiDocumentImporter(new WikiArchiveHelper(maxJsonBytes: 1024), new WikiFormatDetector(new WikiFrontMatterParser()), new WikiDocumentTreeReader(new WikiFrontMatterParser()), new WikiMarkdownConverter(), new DoctrineOrmWikiPageRepository($this->em), $this->pages(), new WikiSlugger(), jsonImporter: $this->jsonImporter(new WikiArchiveHelper(maxJsonBytes: 1024)));
        try {
            $small->import($space, $this->rawZip('big', ['metadata.json' => '{}', 'C.json' => '{"documents": {}, "pad": "' . str_repeat('x', 2000) . '"}']), WikiInterchangeFormat::OutlineJson, $this->author);
            self::fail('A JSON file over the limit must be refused.');
        } catch (WikiInterchangeException $exception) {
            self::assertStringContainsString('exceeds the limit of 1024 bytes per JSON file', $exception->getMessage());
        }

        $deep = $this->importer()->import($space, $this->rawZip('deep', ['metadata.json' => '{}', 'C.json' => str_repeat('[', 600) . str_repeat(']', 600)]), WikiInterchangeFormat::OutlineJson, $this->author);
        self::assertSame(1, $deep->failed);
        self::assertSame(['C.json: not valid JSON (or nested deeper than 512 levels).', 'No documents found in the JSON export.'], $deep->messages);

        // A document nested far deeper than the writer keeps: its text is kept, nothing fails.
        $node = ['type' => 'text', 'text' => 'bottom'];
        for ($i = 0; $i < 200; ++$i) {
            $node = ['type' => 'blockquote', 'content' => [$node]];
        }
        $nested = $this->importer()->import($space, $this->export(['n' => $this->document('n', 'Nested', null, [$node])], []), WikiInterchangeFormat::OutlineJson, $this->author);
        self::assertSame([1, 0], [$nested->created, $nested->failed]);
        self::assertStringContainsString('bottom', (string) $this->page($space, 'nested')->getCurrentRevision()?->getContentHtml());

        self::assertSame([], $this->em->getRepository(WikiAttachment::class)->findAll());
    }

    public function testAConvertedDocumentOverTheLimitFails(): void
    {
        $space    = $this->space('limit');
        $importer = $this->importer(maxDocumentBytes: 1024);
        $report   = $importer->import($space, $this->export(['big' => $this->document('big', 'Big', null, [$this->paragraph([['type' => 'text', 'text' => str_repeat('*', 600)]])])], []), WikiInterchangeFormat::OutlineJson, $this->author);

        self::assertSame([0, 1], [$report->created, $report->failed]);
        self::assertSame(['Big: The document exceeds the limit of 1024 bytes once converted.'], $report->messages);
    }

    public function testAStorageFailureSkipsTheAttachmentAndKeepsThePage(): void
    {
        $space   = $this->space('broken');
        $zip     = $this->export($this->sampleDocuments(), [self::IMAGE_ID => ['id' => self::IMAGE_ID, 'name' => 'logo.png', 'key' => 'uploads/a/logo.png']], ['uploads/a/logo.png' => base64_decode(self::PNG, true)]);
        $storage = new class implements WikiAttachmentStorageInterface {
            public function write(string $key, mixed $stream): void
            {
                throw new RuntimeException('disk full');
            }

            public function readStream(string $key): mixed
            {
                throw new RuntimeException('not used');
            }

            public function delete(string $key): void
            {
            }

            public function keys(): iterable
            {
                return [];
            }
        };
        $report = $this->importer(storage: $storage)->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author);

        self::assertSame([3, 0, 1], [$report->created, $report->attachmentsImported, $report->attachmentsSkipped]);
        self::assertContains('child-page: attachment "logo.png" could not be stored.', $report->messages);
    }

    public function testALockConflictWhileStoringEndsTheImport(): void
    {
        $zip     = $this->export($this->sampleDocuments(), [self::IMAGE_ID => ['id' => self::IMAGE_ID, 'name' => 'logo.png', 'key' => 'uploads/a/logo.png']], ['uploads/a/logo.png' => base64_decode(self::PNG, true)]);
        $storage = new class implements WikiAttachmentStorageInterface {
            public function write(string $key, mixed $stream): void
            {
                throw new TransientStorageFailure(1);
            }

            public function readStream(string $key): mixed
            {
                throw new RuntimeException('not used');
            }

            public function delete(string $key): void
            {
            }

            public function keys(): iterable
            {
                return [];
            }
        };

        $this->expectException(TransientStorageFailure::class);
        $this->importer(storage: $storage)->import($this->space('conflict'), $zip, WikiInterchangeFormat::OutlineJson, $this->author);
    }

    public function testAPageWhoseAttachmentRevisionFailsIsKept(): void
    {
        $space     = $this->space('half');
        $documents = ['img' => $this->document('img', 'Image', null, [$this->paragraph([['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=' . self::IMAGE_ID]]])])];
        $zip       = $this->export($documents, [self::IMAGE_ID => ['id' => self::IMAGE_ID, 'name' => 'logo.png', 'key' => 'uploads/a/logo.png']], ['uploads/a/logo.png' => base64_decode(self::PNG, true)]);

        // The text alone fits the limit, the text with its image does not.
        $report = $this->importer(maxDocumentBytes: 10)->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author);

        self::assertSame([1, 0, 1], [$report->created, $report->failed, $report->attachmentsImported]);
        self::assertSame(['image: imported without its attachments (The document exceeds the limit of 10 bytes once converted.).'], $report->messages);
    }

    public function testAnUpdateStoresAChangedFileAgain(): void
    {
        $space = $this->space('changed');
        $files = static fn (string $bytes): array => ['uploads/a/logo.png' => $bytes];
        $meta  = [self::IMAGE_ID => ['id' => self::IMAGE_ID, 'name' => 'logo.png', 'key' => 'uploads/a/logo.png']];
        $this->importer()->import($space, $this->export($this->sampleDocuments(), $meta, $files(base64_decode(self::PNG, true))), WikiInterchangeFormat::OutlineJson, $this->author);

        $other  = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAQAAABeK7cBAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
        $report = $this->importer()->import($space, $this->export($this->sampleDocuments(), $meta, $files(base64_decode($other, true))), WikiInterchangeFormat::OutlineJson, $this->author, true);

        self::assertSame([3, 1], [$report->updated, $report->attachmentsImported]);
        self::assertCount(2, $this->em->getRepository(WikiAttachment::class)->findAll());
    }

    public function testASlugTakenMeanwhileFailsTheDocument(): void
    {
        $space      = $this->space('race');
        $repository = $this->createMock(WikiPageRepositoryInterface::class);
        $repository->method('findActiveBySpace')->willReturn([]);
        $repository->method('countBySpaceAndSlug')->willReturn(0);
        $repository->method('save')->willThrowException(new UniqueConstraintViolationException($this->createMock(DriverException::class), null));
        $pages = new WikiPageService($repository, $this->createMock(WikiPageRevisionRepositoryInterface::class), new WikiSlugger(), new WikiHtmlSanitizer(), new EventDispatcher());
        $json  = new WikiJsonExportImporter(new WikiJsonExportReader(new WikiArchiveHelper()), new WikiProseMirrorMarkdownWriter(), new WikiMarkdownConverter(), $repository, $pages, new WikiSlugger());

        $report = new WikiImportReport();
        $root   = $this->dir . '/race';
        (new Filesystem())->mkdir($root);
        file_put_contents($root . '/metadata.json', '{}');
        file_put_contents($root . '/C.json', json_encode(['documents' => ['a' => $this->document('a', 'Alpha', null, [])]], JSON_THROW_ON_ERROR));
        $json->import($space, $root, $this->author, false, false, null, $report);

        self::assertSame(1, $report->failed);
        self::assertSame(['Alpha: another write took its slug meanwhile; import it again.'], $report->messages);
    }

    /** Audit ZKU-L-2: a file several pages point at is stored once, for the first; the others link to that copy. */
    public function testAFileSharedByPagesIsStoredOnce(): void
    {
        $space = $this->space('shared');
        $image = static fn (): array => ['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=' . self::IMAGE_ID]];
        $zip   = $this->export([
            'a' => $this->document('a', 'First', null, [$this->paragraph([$image()])]),
            'b' => $this->document('b', 'Second', null, [$this->paragraph([$image(), $image()])]),
        ], [self::IMAGE_ID => ['id' => self::IMAGE_ID, 'documentId' => 'b', 'name' => 'logo.png', 'key' => 'uploads/logo.png']], ['uploads/logo.png' => base64_decode(self::PNG, true)]);

        $dry = $this->importer()->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author, false, true);
        self::assertSame([2, 1, 0], [$dry->created, $dry->attachmentsImported, $dry->attachmentsSkipped]);

        $report = $this->importer()->import($space, $zip, WikiInterchangeFormat::OutlineJson, $this->author);
        self::assertSame([2, 1, 0], [$report->created, $report->attachmentsImported, $report->attachmentsSkipped]);
        $attachments = $this->em->getRepository(WikiAttachment::class)->findAll();
        self::assertCount(1, $attachments);
        self::assertSame($this->page($space, 'first')->getId(), $attachments[0]->getPage()->getId());
        self::assertStringContainsString('/attachments/' . $attachments[0]->getId(), (string) $this->page($space, 'second')->getCurrentRevision()?->getContentHtml());
    }

    /** Audit ZKU-L-2: files over the per-page and per-import limits are skipped, each limit reported once. */
    public function testTheAttachmentLimitsSkipTheRest(): void
    {
        $files       = [];
        $attachments = [];
        $images      = [];
        foreach (['1', '2', '3', '4', '5'] as $n) {
            $id                               = '11111111-2222-4333-8444-00000000000' . $n;
            $attachments[$id]                 = ['id' => $id, 'name' => 'f' . $n . '.png', 'key' => 'uploads/f' . $n . '.png'];
            $files['uploads/f' . $n . '.png'] = base64_decode(self::PNG, true) . $n;
            $images[$n]                       = ['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=' . $id]];
        }
        $zip = $this->export([
            'a' => $this->document('a', 'A', null, [$this->paragraph([$images['1'], $images['2'], $images['3']])]),
            'b' => $this->document('b', 'B', null, [$this->paragraph([$images['4'], $images['5']])]),
            'c' => $this->document('c', 'C', null, [$this->paragraph([$images['1'], $images['5']])]),
        ], $attachments, $files);
        $expected = [
            'a: 2 attachment(s) skipped: a page gets at most 1.',
            'The import stores at most 2 attachments; the others are skipped.',
        ];

        foreach ([true, false] as $dryRun) {
            $space  = $this->space($dryRun ? 'limits-dry' : 'limits');
            $report = $this->jsonImporter(maxPerImport: 2, maxPerPage: 1);
            $result = new WikiImportReport();
            $report->import($space, $this->extract($zip), $this->author, false, $dryRun, null, $result);

            // a: 1 stored, 2 over the page limit; b: 1 stored, 1 over the import limit; c: links f1, f5 over the limit.
            self::assertSame([3, 2, 4], [$result->created, $result->attachmentsImported, $result->attachmentsSkipped], implode("\n", $result->messages));
            self::assertSame($expected, $result->messages);
        }
        self::assertCount(2, $this->em->getRepository(WikiAttachment::class)->findAll());
    }

    /** Audit ZKU-I-1: an existing page the user may not edit is not updated, given files or used as a parent. */
    public function testAnExistingPageTheUserMayNotEditIsSkipped(): void
    {
        $space = $this->space('edit');
        $zip   = $this->export($this->sampleDocuments(), [self::IMAGE_ID => ['id' => self::IMAGE_ID, 'name' => 'logo.png', 'key' => 'uploads/logo.png']], ['uploads/logo.png' => base64_decode(self::PNG, true)]);
        $this->importer()->import($space, $this->export(['parent' => $this->document('parent', 'Parent', null, [])], []), WikiInterchangeFormat::OutlineJson, $this->author);
        $parent = $this->page($space, 'parent');

        $report = new WikiImportReport();
        $this->jsonImporter()->import($space, $this->extract($zip), $this->author, true, false, null, $report, []);

        self::assertSame([0, 0, 1, 2], [$report->created, $report->updated, $report->skipped, $report->failed]);
        self::assertSame('Skipped existing page "parent".', $report->messages[0]);
        self::assertSame(1, $this->page($space, 'parent')->getCurrentRevision()?->getRevisionNumber());
        self::assertSame([], $this->em->getRepository(WikiAttachment::class)->findAll());

        // Editable: updated as before.
        $editable = new WikiImportReport();
        $this->jsonImporter()->import($space, $this->extract($zip), $this->author, true, false, null, $editable, [$parent->getId() => true]);
        self::assertSame([2, 1, 0], [$editable->created, $editable->updated, $editable->failed]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function sampleDocuments(): array
    {
        return [
            // Children first in the file: the import still creates the parent first.
            'child' => $this->document('child', 'Child page', 'parent', [
                $this->paragraph([['type' => 'text', 'text' => 'Back to '], ['type' => 'text', 'text' => 'the parent', 'marks' => [['type' => 'link', 'attrs' => ['href' => '/doc/parent-PaReNt0001']]]]]),
                $this->paragraph([['type' => 'image', 'attrs' => ['src' => '/api/attachments.redirect?id=' . self::IMAGE_ID, 'alt' => 'Logo']]]),
            ], 'ChIlD00001'),
            'twin'   => $this->document('twin', 'Child page', 'parent', []),
            'parent' => $this->document('parent', 'Parent', null, [
                ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Intro']]],
                $this->paragraph([['type' => 'text', 'text' => 'Bold', 'marks' => [['type' => 'strong']]], ['type' => 'text', 'text' => ' <script>alert(1)</script> '], ['type' => 'text', 'text' => 'child', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.test/doc/child-page-ChIlD00001']]]]]),
            ], 'PaReNt0001'),
        ];
    }

    /**
     * @param list<array<string, mixed>> $content
     *
     * @return array<string, mixed>
     */
    private function document(string $id, string $title, ?string $parentId, array $content, ?string $urlId = null): array
    {
        return ['id' => $id, 'urlId' => $urlId, 'title' => $title, 'parentDocumentId' => $parentId, 'data' => ['type' => 'doc', 'content' => $content]];
    }

    /**
     * @param list<array<string, mixed>> $content
     *
     * @return array<string, mixed>
     */
    private function paragraph(array $content): array
    {
        return ['type' => 'paragraph', 'content' => $content];
    }

    /**
     * @param array<string, array<string, mixed>> $documents
     * @param array<string, array<string, mixed>> $attachments
     * @param array<string, false|string> $files
     */
    private function export(array $documents, array $attachments, array $files = []): string
    {
        return $this->rawZip('export', [
            'metadata.json' => json_encode(['exportVersion' => 1, 'version' => '0.0.0'], JSON_THROW_ON_ERROR),
            'Docs.json'     => json_encode(['collection' => ['name' => 'Docs'], 'documents' => $documents, 'attachments' => $attachments], JSON_THROW_ON_ERROR),
        ] + $files);
    }

    /** The export of a ZIP extracted to a directory (as {@see WikiDocumentImporter} does). */
    private function extract(string $zip): string
    {
        return (new WikiArchiveHelper())->extractZip($zip, true);
    }

    /**
     * @param array<string, false|string> $entries
     */
    private function rawZip(string $name, array $entries): string
    {
        $path = $this->dir . '/src/' . $name . '-' . count($entries) . '-' . uniqid() . '.zip';
        $zip  = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        foreach ($entries as $entry => $content) {
            $zip->addFromString($entry, (string) $content);
        }
        $zip->close();

        return $path;
    }

    private function space(string $slug): WikiSpace
    {
        $space = new WikiSpace($slug, $slug, WikiSpaceOwnerScope::Team, 'team-1');
        $this->em->persist($space);
        $this->em->flush();

        return $space;
    }

    private function page(WikiSpace $space, string $slug): WikiPage
    {
        $page = $this->em->getRepository(WikiPage::class)->findOneBy(['space' => $space, 'slug' => $slug]);
        self::assertInstanceOf(WikiPage::class, $page, $slug);
        $this->em->refresh($page);

        return $page;
    }

    private function pages(): WikiPageService
    {
        return new WikiPageService(
            new DoctrineOrmWikiPageRepository($this->em),
            new DoctrineOrmWikiPageRevisionRepository($this->em),
            new WikiSlugger(),
            new WikiHtmlSanitizer(),
            new EventDispatcher(),
            attachmentFilter: new WikiAttachmentReferenceFilter(new DoctrineOrmWikiAttachmentRepository($this->em)),
            runner: new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0),
        );
    }

    private function jsonImporter(
        WikiArchiveHelper $archive = new WikiArchiveHelper(),
        string $editorType = 'tiptap',
        bool $attachments = true,
        ?WikiAttachmentScannerInterface $scanner = null,
        int $maxDocumentBytes = WikiArchiveHelper::DEFAULT_MAX_DOCUMENT_BYTES,
        ?WikiAttachmentStorageInterface $storage = null,
        int $maxPerImport = WikiJsonExportImporter::DEFAULT_MAX_ATTACHMENTS_PER_IMPORT,
        int $maxPerPage = WikiJsonExportImporter::DEFAULT_MAX_ATTACHMENTS_PER_PAGE,
    ): WikiJsonExportImporter {
        $routes = new RouteCollection();
        $routes->add('page_view_route', new Route('/wiki/{spaceSlug}/pages/{pageSlug}'));
        $routes->add('download_route', new Route('/wiki/{spaceSlug}/attachments/{attachmentId}'));
        $attachmentRepository = new DoctrineOrmWikiAttachmentRepository($this->em);

        return new WikiJsonExportImporter(
            new WikiJsonExportReader($archive),
            new WikiProseMirrorMarkdownWriter(),
            new WikiMarkdownConverter(),
            new DoctrineOrmWikiPageRepository($this->em),
            $this->pages(),
            new WikiSlugger(),
            new WikiImportUrls(new UrlGenerator($routes, new RequestContext()), [
                'page_view'           => ['path' => '', 'name' => 'page_view_route'],
                'attachment_download' => ['path' => '', 'name' => 'download_route'],
            ]),
            new WikiAttachmentService(
                $attachmentRepository,
                $storage ?? new LocalWikiAttachmentStorage($this->dir . '/storage'),
                $scanner ?? new NullWikiAttachmentScanner(),
                new ConfiguredWikiAttachmentLimitsProvider(),
                new EventDispatcher(),
                runner: new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0),
            ),
            $attachmentRepository,
            $attachments,
            $editorType,
            $maxDocumentBytes,
            $maxPerImport,
            $maxPerPage,
        );
    }

    private function importer(
        string $editorType = 'tiptap',
        bool $attachments = true,
        ?WikiAttachmentScannerInterface $scanner = null,
        int $maxDocumentBytes = WikiArchiveHelper::DEFAULT_MAX_DOCUMENT_BYTES,
        ?WikiAttachmentStorageInterface $storage = null,
    ): WikiDocumentImporter {
        $parser = new WikiFrontMatterParser();
        $json   = $this->jsonImporter(new WikiArchiveHelper(), $editorType, $attachments, $scanner, $maxDocumentBytes, $storage);

        return new WikiDocumentImporter(new WikiArchiveHelper(), new WikiFormatDetector($parser), new WikiDocumentTreeReader($parser), new WikiMarkdownConverter(), new DoctrineOrmWikiPageRepository($this->em), $this->pages(), new WikiSlugger(), null, $editorType, null, $json);
    }
}
