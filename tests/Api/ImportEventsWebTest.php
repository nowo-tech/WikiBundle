<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessChangedEvent;
use Nowo\WikiBundle\Space\WikiSpaceAccessEvents;
use Nowo\WikiBundle\Space\WikiSpaceAccessEventsInterface;
use Nowo\WikiBundle\Space\WikiSpaceImportEventsInterface;
use Nowo\WikiBundle\Tests\Api\App\ApiImportEvents;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

use function array_map;
use function file_put_contents;
use function sys_get_temp_dir;
use function uniqid;

/**
 * 2.17.0: every import is announced with its counters, the failed documents included — from the web, from
 * `wiki:import` and through the public service — and a host's decorator of that service hears all of them.
 */
final class ImportEventsWebTest extends ApiTestCase
{
    /** @var array<string, mixed> */
    protected static array $wikiConfig = ['import_export' => ['enabled' => true], 'web_ui' => ['import_export' => 'dialog'], 'security' => ['access_roles' => ['ROLE_USER'], 'roles' => ['import' => ['ROLE_USER']]]];

    protected static bool $slugLocator = true;

    private string $dir;

    /** @var list<array<string, scalar|null>> */
    private array $announced = [];

    protected function setUp(): void
    {
        parent::setUp();
        ApiImportEvents::$heard = [];
        $this->dir              = sys_get_temp_dir() . '/wiki-import-events-' . uniqid('', true);
        (new Filesystem())->mkdir($this->dir);
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(WikiEvents::SPACE_ACCESS_CHANGED, function (WikiSpaceAccessChangedEvent $event): void {
            $this->announced[] = ['actor' => $event->actorId()] + $event->after;
        });
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    public function testTheWebImportIsAnnouncedWithItsFailures(): void
    {
        $this->upload($this->zip(['good.md' => "---\nwiki_slug: good\n---\nText", 'bad.md' => "---\nwiki_slug: not a slug\n---\nText"]), 'outline');
        self::assertSame([['actor' => 'u-ana', 'format' => 'outline', 'created' => 1, 'updated' => 0, 'skipped' => 0, 'failed' => 1]], $this->announced);

        // Every document failed: announced all the same.
        $this->upload($this->zip(['bad.md' => "---\nwiki_slug: not a slug\n---\nText"]), 'auto');
        self::assertSame(['actor' => 'u-ana', 'format' => 'auto', 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 1], $this->announced[1]);
        self::assertSame([['eng', 'outline', 1, 1], ['eng', 'auto', 0, 1]], ApiImportEvents::$heard);

        // A refused archive imports nothing and announces nothing.
        file_put_contents($this->dir . '/broken.zip', 'not an archive');
        $this->upload($this->dir . '/broken.zip', 'auto');
        self::assertCount(2, $this->announced);
        self::assertCount(2, ApiImportEvents::$heard);
    }

    public function testTheCommandIsAnnouncedButNotItsDryRun(): void
    {
        $zip     = $this->zip(['bad.md' => "---\nwiki_slug: not a slug\n---\nText"]);
        $command = new CommandTester((new Application($this->client->getKernel()))->find('wiki:import'));
        $command->execute(['space' => 'eng', 'source' => $zip, '--author-id' => 'u-ana', '--dry-run' => true]);
        self::assertSame([[], []], [$this->announced, ApiImportEvents::$heard]);

        $command->execute(['space' => 'eng', 'source' => $zip, '--author-id' => 'u-ana']);
        self::assertSame([['actor' => 'u-ana', 'format' => 'auto', 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 1]], $this->announced);
        self::assertSame([['eng', 'auto', 0, 1]], ApiImportEvents::$heard);
    }

    /** 2.17.0: a document may come before its parent, from the web and from the command. */
    public function testAnArchiveWithSubPagesBeforeTheirParentIsImportedWhole(): void
    {
        $this->upload($this->zip(['a-sub.md' => "---\nwiki_slug: a-sub\nwiki_parent: z-top\n---\nText", 'z-top.md' => "---\nwiki_slug: z-top\n---\nText"]), 'auto');
        $command = new CommandTester((new Application($this->client->getKernel()))->find('wiki:import'));
        $command->execute(['space' => 'eng', 'source' => $this->zip(['b-sub.md' => "---\nwiki_slug: b-sub\nwiki_parent: y-top\n---\nText", 'y-top.md' => "---\nwiki_slug: y-top\n---\nText"]), '--author-id' => 'u-ana']);

        self::assertSame([[2, 0], [2, 0]], array_map(static fn (array $after): array => [$after['created'], $after['failed']], $this->announced));
        $this->wikiEm()->clear();
        $pages = $this->wikiEm()->getRepository(WikiPage::class);
        self::assertSame('z-top', $pages->findOneBy(['slug' => 'a-sub'])?->getParent()?->getSlug());
        self::assertSame('y-top', $pages->findOneBy(['slug' => 'b-sub'])?->getParent()?->getSlug());
    }

    public function testBothServicesArePublic(): void
    {
        // The kernel's own container: private services are not in it.
        $container = $this->client->getKernel()->getContainer();
        self::assertInstanceOf(WikiSpaceAccessEvents::class, $container->get(WikiSpaceAccessEventsInterface::class));
        self::assertInstanceOf(ApiImportEvents::class, $container->get(WikiSpaceImportEventsInterface::class));
    }

    private function upload(string $zip, string $format): void
    {
        $this->client->loginUser($this->ana, 'main');
        $crawler = $this->client->request('GET', '/tools/wiki/spaces/eng/import');
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $form = $crawler->filterXPath('//form[@enctype="multipart/form-data"]')->form();
        $this->client->request('POST', '/tools/wiki/spaces/eng/import', ['format' => $format] + $form->getPhpValues(), ['archive' => new UploadedFile($zip, 'archive.zip', 'application/zip', null, true)]);
        self::assertSame(Response::HTTP_FOUND, $this->client->getResponse()->getStatusCode());
    }

    /** @param array<string, string> $entries */
    private function zip(array $entries): string
    {
        $path = $this->dir . '/' . uniqid('', true) . '.zip';
        $zip  = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE));
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }
}
