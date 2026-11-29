<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Api;

use Nowo\WikiBundle\Doctrine\WikiEntityManagerProvider;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceLifecycleEvent;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Published\WikiPagePublication;
use Nowo\WikiBundle\Published\WikiPagePublicationEvent;
use Nowo\WikiBundle\Published\WikiPublicationOperationsInterface;
use Nowo\WikiBundle\Published\WikiPublishedArticle;
use Nowo\WikiBundle\Published\WikiPublishedArticleSearchInterface;
use Nowo\WikiBundle\Published\WikiPublishedPageSummary;
use Nowo\WikiBundle\Published\WikiPublishedReaderInterface;
use Nowo\WikiBundle\Published\WikiPublishedScope;
use Nowo\WikiBundle\Published\WikiPublishVersionConflictException;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Space\WikiSpaceAccessDeniedException;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleInterface;
use Nowo\WikiBundle\Space\WikiSpaceNotFoundException;
use Nowo\WikiBundle\Space\WikiSpaceStateException;
use Nowo\WikiBundle\Space\WikiSpaceVersionConflictException;
use Nowo\WikiBundle\Tests\Api\App\ApiKernel;
use Nowo\WikiBundle\Tests\Api\App\ApiTestHost;
use Nowo\WikiBundle\ValueObject\WikiSpaceSnapshot;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_map;
use function sort;

/**
 * 2.3 (spec 005, `published_spaces`): the anonymous routes, the read model, the search port and the publication
 * operations in a host kernel (Milkdown editor). Hidden is 404 (never 403), another owner's space is never listed,
 * search returns public pages only and no author field, a link to a page that is not public never leaks its title.
 */
final class PublishedSpacesWebTest extends ApiTestCase
{
    protected static array $wikiConfig = ['published_spaces' => ['enabled' => true, 'max_age' => 120]];

    private WikiPage $guide;

    private WikiPage $faq;

    private WikiPage $secret;

    private WikiPage $orphan;

    private WikiPage $faqChild;

    /** @var list<string> */
    private array $heard = [];

    protected function setUp(): void
    {
        parent::setUp();
        ApiTestHost::$grants = [
            'u-ana' => ['eng' => [WikiAction::View, WikiAction::Edit, WikiAction::Manage], 'ops' => [WikiAction::View, WikiAction::Manage]],
            'u-bob' => ['eng' => [WikiAction::View, WikiAction::Edit]],
        ];
        // Another owner's published space with the same slug as ours: never seen from owner-1.
        $em      = $this->wikiEm();
        $foreign = new WikiSpace('kb', 'Foreign KB', WikiSpaceOwnerScope::Team, 'owner-9');
        $em->persist($foreign);
        $em->flush();

        $this->secret   = $this->page($this->eng, 'Secret Roadmap', 'Codename **Falcon** ships in Q3.');
        $this->faq      = $this->page($this->eng, 'FAQ', 'Questions and answers about **widgets**.');
        $this->faqChild = $this->page($this->eng, 'Billing', 'How billing of widgets works.', $this->faq);
        $this->orphan   = $this->page($this->eng, 'Orphan', 'Below a hidden page.', $this->secret);
        $this->guide    = $this->page($this->eng, 'Guide', "Read [[wiki:{$this->faq->getId()}]] and [[wiki:{$this->secret->getId()}]].\n\n"
            . '[plain faq](/tools/wiki/spaces/eng/pages/faq) [plain secret](/tools/wiki/spaces/eng/pages/secret-roadmap) '
            . '[space](/tools/wiki/spaces/eng) [index](/tools/wiki) [external](https://example.org/x) [mail](mailto:a@example.org) '
            . "[other host](https://elsewhere.example/tools/wiki/spaces/eng/pages/secret-roadmap) [relative](notes/intro) [anchor](#top)\n\n"
            . "![file](/tools/wiki/spaces/eng/attachments/0b6b1c2e-1111-4222-8333-944455556666) ![upper](/tools/wiki/spaces/eng/%41ttachments/0B6B1C2E-1111-4222-8333-944455556666)\n\n"
            . 'Bare https://app.example/tools/wiki/spaces/eng/pages/secret-roadmap, auto <https://app.example/tools/wiki/spaces/eng/pages/secret-roadmap> '
            . 'public <https://app.example/tools/wiki/spaces/eng/pages/faq> code `/tools/wiki/spaces/eng/pages/secret-roadmap` '
            . "[https://app.example/tools/wiki/spaces/eng/pages/secret-roadmap](https://app.example/tools/wiki/spaces/eng/pages/secret-roadmap).\n\n"
            // Audit ZEM-v-M1: trailing slash, entity-adjacent, www., host-only, raw HTML as text, combinations.
            . 'Slash https://app.example/tools/wiki/spaces/eng/pages/secret-roadmap/ quoted "https://app.example/tools/wiki/spaces/eng/pages/secret-roadmap" '
            . 'angle `<https://app.example/tools/wiki/spaces/eng/pages/secret-roadmap>` www www.app.example/tools/wiki/spaces/eng/pages/secret-roadmap '
            . 'host app.example/tools/wiki/spaces/eng/pages/secret-roadmap raw <a href="/tools/wiki/spaces/eng/pages/secret-roadmap">raw</a> '
            . 'combo WWW.APP.EXAMPLE/%74ools/wiki/spaces/eng/pages/secret%2Droadmap/?x=1#y upper /TOOLS/WIKI/spaces/eng/pages/faq '
            . "public-slash https://app.example/tools/wiki/spaces/eng/pages/faq/ end.\n\n"
            . "```\n<https://app.example/tools/wiki/spaces/eng/pages/secret-roadmap>&gt;\n```\n\n"
            . "[titled](https://example.org/t \"see /tools/wiki/spaces/eng/pages/secret-roadmap\") ![pic](/tools/wiki/spaces/eng/pages/secret-roadmap)\n\nAsk @ana about widgets.");
        $foreignPage = $this->page($foreign, 'Foreign widgets', 'Widgets of another tenant.');

        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        foreach ([WikiEvents::SPACE_PUBLISHED, WikiEvents::SPACE_UNPUBLISHED] as $name) {
            $dispatcher->addListener($name, function (WikiSpaceLifecycleEvent $event) use ($name): void {
                $this->heard[] = $name . ':' . $event->space->slug . '@' . $event->space->version;
            });
        }
        foreach ([WikiEvents::PAGE_PUBLISHED, WikiEvents::PAGE_UNPUBLISHED] as $name) {
            $dispatcher->addListener($name, function (WikiPagePublicationEvent $event) use ($name): void {
                $this->heard[] = $name . ':' . $event->page->slug . '@' . $event->publication->version;
            });
        }

        $ops = $this->ops();
        $ops->publishSpace($this->eng->getId());
        $ops->publishSpace($foreign->getId());
        foreach ([$this->guide, $this->faq, $this->faqChild, $this->orphan, $foreignPage] as $page) {
            $ops->publishPage($page->getId());
        }
        $this->heard = [];
    }

    public function testSpacesListsOnlyTheOwnersPublishedSpacesWithCacheHeaders(): void
    {
        $this->client->request('GET', '/kb/owner-1');
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();
        self::assertStringContainsString('Engineering', $html);
        self::assertStringNotContainsString('Foreign KB', $html);
        self::assertStringNotContainsString('Operations', $html);
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('max-age=120', (string) $response->headers->get('Cache-Control'));
        self::assertNotNull($response->getEtag());
        self::assertSame([], $response->headers->getCookies());

        // A matching validator: 304.
        $this->client->request('GET', '/kb/owner-1', [], [], ['HTTP_IF_NONE_MATCH' => $response->getEtag()]);
        self::assertSame(304, $this->client->getResponse()->getStatusCode());

        // Unknown owner, an owner with no published space, a segment the resolver refuses: 404.
        foreach (['/kb/owner-404', '/kb/owner-2', '/kb/-bad'] as $path) {
            $this->client->request('GET', $path);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $path);
        }
    }

    public function testSearchPageShowsPublicPagesOnly(): void
    {
        $this->client->request('GET', '/kb/owner-1', ['q' => 'widgets', 'space' => 'eng']);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('FAQ', $html);
        self::assertStringContainsString('/kb/owner-1/eng/faq', $html);
        self::assertStringNotContainsString('Foreign widgets', $html);

        $this->client->request('GET', '/kb/owner-1', ['q' => 'Falcon', 'space' => 'unknown']);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('Secret Roadmap', $html);
        self::assertStringNotContainsString('Falcon</', $html);
    }

    public function testSpaceIndexListsPublicPagesOnly(): void
    {
        $this->client->request('GET', '/kb/owner-1/eng');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        foreach (['Guide', 'FAQ', 'Billing', 'Orphan'] as $title) {
            self::assertStringContainsString($title, $html);
        }
        self::assertStringNotContainsString('Secret Roadmap', $html);
        self::assertStringContainsString('data-parent="faq"', $html);

        $index = $this->reader()->space($this->scope(), 'eng');
        self::assertNotNull($index);
        $parents = [];
        foreach ($index->pages as $page) {
            $parents[$page->slug] = $page->parentSlug;
        }
        self::assertNull($parents['orphan'], 'the hidden parent is never named');
        self::assertSame('faq', $parents['billing']);

        foreach (['/kb/owner-1/ops', '/kb/owner-1/nope', '/kb/owner-9/eng'] as $path) {
            $this->client->request('GET', $path);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $path);
        }
    }

    public function testHiddenPagesAre404Anonymously(): void
    {
        $draft = $this->draft('Draft notes');
        $this->ops()->publishPage($draft->getId());
        $archived = $this->page($this->eng, 'Old page', 'Old.');
        $this->ops()->publishPage($archived->getId());
        $this->pages()->archive($this->wikiEm()->find(WikiPage::class, $archived->getId()) ?? $archived, $this->ana);

        $cases = [
            'unpublished page'            => '/kb/owner-1/eng/secret-roadmap',
            'draft page'                  => '/kb/owner-1/eng/draft-notes',
            'archived page'               => '/kb/owner-1/eng/old-page',
            'unknown page'                => '/kb/owner-1/eng/missing',
            'other owner'                 => '/kb/owner-9/eng/faq',
            'other owner same space slug' => '/kb/owner-1/kb/foreign-widgets',
        ];
        foreach ($cases as $case => $path) {
            $this->client->request('GET', $path);
            $response = $this->client->getResponse();
            self::assertSame(404, $response->getStatusCode(), $case);
            self::assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'), $case);
        }

        // The page in a space that is no longer published: 404 too.
        $this->ops()->unpublishSpace($this->eng->getId());
        $this->client->request('GET', '/kb/owner-1/eng/faq');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testPageViewNeverLeaksAHiddenLinkOrAuthor(): void
    {
        $this->client->request('GET', '/kb/owner-1/eng/guide');
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();

        self::assertStringContainsString('href="/kb/owner-1/eng/faq"', $html);
        self::assertStringNotContainsString('Secret Roadmap', $html);
        self::assertStringNotContainsString($this->secret->getId(), $html);
        self::assertStringNotContainsString('href="/tools/wiki/spaces/eng/pages/secret-roadmap"', $html, 'the private link to the hidden page lost its URL');
        self::assertStringContainsString('Content not visible', $html);
        self::assertStringContainsString('plain secret', $html);
        self::assertStringContainsString('<a href="/kb/owner-1/eng">space</a>', $html);
        self::assertStringNotContainsString('href="/tools/wiki', $html);
        self::assertStringContainsString('href="https://example.org/x"', $html);
        self::assertStringContainsString('href="mailto:a', $html);
        // Audit ZEM-M1: absolute links on any host, bare URLs, autolinks and URLs in code never show a hidden page.
        self::assertStringNotContainsString('elsewhere.example', $html);
        self::assertStringContainsString('other host', $html);
        self::assertStringNotContainsString('secret-roadmap', $html, 'no slug of the hidden page in any form');
        self::assertStringNotContainsString('app.example', $html);
        self::assertStringContainsString('public <a href="/kb/owner-1/eng/faq">/kb/owner-1/eng/faq</a>', $html);
        self::assertStringContainsString('Bare Content not visible,', $html);
        self::assertStringNotContainsString('0B6B1C2E', $html);
        self::assertStringNotContainsString('roadmap', $html);
        self::assertStringContainsString('<a href="https://example.org/t">titled</a>', $html, 'an attribute holding a private path is dropped');
        self::assertStringNotContainsString('<img', $html, 'an image whose source is a private path goes');
        self::assertStringNotContainsString('%74ools', $html);
        self::assertStringNotContainsString('TOOLS/WIKI', $html, 'a case variant is hidden (deny by default), even of a public page');
        self::assertStringNotContainsString('/tools/wiki', $html);
        self::assertStringContainsString('public-slash <a href="/kb/owner-1/eng/faq">/kb/owner-1/eng/faq</a> end.', $html);
        self::assertStringContainsString('quoted &#34;Content not visible&#34;', $html);
        self::assertStringContainsString('<code>&lt;Content not visible&gt;&amp;gt;', $html, 'a URL next to an escaped character in a code block');

        // A forged Host header changes nothing (the request host never decides what is private).
        $this->client->request('GET', '/kb/owner-1/eng/guide', [], [], ['HTTP_HOST' => 'app.example']);
        $forged = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('secret-roadmap', $forged);
        self::assertSame('Accept-Language', $this->client->getResponse()->headers->get('Vary'));
        self::assertStringNotContainsString('0b6b1c2e-1111-4222-8333-944455556666', $html);
        self::assertStringContainsString('&#64;ana about widgets', $html, 'a mention stays as written, never a name or link');
        self::assertStringNotContainsString('u-ana', $html);
        self::assertStringNotContainsString('comment', $html);
        self::assertStringContainsString('max-age=120', (string) $response->headers->get('Cache-Control'));

        $view = $this->reader()->page($this->scope(), 'eng', 'guide');
        self::assertNotNull($view);
        self::assertStringStartsWith('"', $view->etag);
        self::assertSame($view->page->updatedAt, $view->updatedAt());

        // Publishing the linked page changes the body and its validator.
        $this->ops()->publishPage($this->secret->getId());
        $after = $this->reader()->page($this->scope(), 'eng', 'guide');
        self::assertNotNull($after);
        self::assertStringContainsString('Secret Roadmap', $after->html);
        self::assertNotSame($view->etag, $after->etag);
    }

    public function testShortQueryIsNotSearched(): void
    {
        $this->client->request('GET', '/kb/owner-1', ['q' => 'wi']);
        self::assertStringContainsString('Type at least 3 characters.', (string) $this->client->getResponse()->getContent());
    }

    public function testBreadcrumbsAreReadAgainAfterAnotherWorkerChangedAnAncestor(): void
    {
        $billing = $this->reader()->page($this->scope(), 'eng', 'billing');
        self::assertNotNull($billing);
        self::assertSame(['FAQ'], array_map(static fn (WikiPublishedPageSummary $crumb): string => $crumb->title, $billing->breadcrumbs));

        // Another worker (a second kernel on the same database) renames, then unpublishes the parent.
        $other = new ApiKernel(self::$apiConfig, self::$wikiConfig, self::$withFirewall, self::$legacySpaceChecker, self::$debug, self::$slugLocator);
        $other->boot();
        $container = $other->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $wiki = $container->get(WikiEntityManagerProvider::class);
        self::assertInstanceOf(WikiEntityManagerProvider::class, $wiki);
        $wiki->get()->getConnection()->executeStatement("UPDATE wiki_pages SET title = 'FAQ (renamed)' WHERE id = ?", [$this->faq->getId()]);
        $renamed = $this->reader()->page($this->scope(), 'eng', 'billing');
        self::assertNotNull($renamed);
        self::assertSame(['FAQ (renamed)'], array_map(static fn (WikiPublishedPageSummary $crumb): string => $crumb->title, $renamed->breadcrumbs));

        $otherOps = $container->get(WikiPublicationOperationsInterface::class);
        self::assertInstanceOf(WikiPublicationOperationsInterface::class, $otherOps);
        $otherOps->unpublishPage($this->faq->getId());
        $other->shutdown();

        $after = $this->reader()->page($this->scope(), 'eng', 'billing');
        self::assertNotNull($after);
        self::assertSame([], $after->breadcrumbs);
    }

    public function testArchiveAndTrashTakeThePublicationBack(): void
    {
        $em   = $this->wikiEm();
        $page = $em->find(WikiPage::class, $this->faq->getId());
        self::assertInstanceOf(WikiPage::class, $page);
        $this->pages()->archive($page, $this->ana);
        $this->pages()->unarchive($em->find(WikiPage::class, $this->faq->getId()) ?? $page, $this->ana);
        self::assertFalse($this->ops()->pagePublication($this->faq->getId())->isPublished(), 'unarchiving never republishes');

        $lifecycle = self::getContainer()->get(WikiSpaceLifecycleInterface::class);
        self::assertInstanceOf(WikiSpaceLifecycleInterface::class, $lifecycle);
        $lifecycle->archiveSpace($this->eng->getId());
        self::assertFalse($lifecycle->unarchiveSpace($this->eng->getId())->isPublished(), 'unarchiving the space never republishes it');
        $this->client->request('GET', '/kb/owner-1/eng/guide');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testBreadcrumbsShowPublicAncestorsOnly(): void
    {
        $billing = $this->reader()->page($this->scope(), 'eng', 'billing');
        self::assertNotNull($billing);
        self::assertSame(['faq'], array_map(static fn (WikiPublishedPageSummary $crumb): string => $crumb->slug, $billing->breadcrumbs));
        self::assertSame('faq', $billing->page->parentSlug);

        $orphan = $this->reader()->page($this->scope(), 'eng', 'orphan');
        self::assertNotNull($orphan);
        self::assertSame([], $orphan->breadcrumbs);
        self::assertNull($orphan->page->parentSlug);

        $this->client->request('GET', '/kb/owner-1/eng/billing');
        self::assertStringContainsString('href="/kb/owner-1/eng/faq"', (string) $this->client->getResponse()->getContent());
    }

    public function testSearchPortReturnsPublishedOnlyWithoutAuthorFields(): void
    {
        $search = self::getContainer()->get(WikiPublishedArticleSearchInterface::class);
        self::assertInstanceOf(WikiPublishedArticleSearchInterface::class, $search);

        $hits = $search->search($this->scope(), 'widgets', 10);
        self::assertSame(['billing', 'faq', 'guide'], $this->sortedSlugs($hits));
        foreach ($hits as $hit) {
            self::assertSame('eng', $hit->spaceSlug);
            self::assertSame(['scope' => 'owner-1', 'spaceSlug' => 'eng', 'pageSlug' => $hit->pageSlug], $hit->routeParameters);
            self::assertSame('http://localhost/kb/owner-1/eng/' . $hit->pageSlug, $hit->url);
        }
        $properties = array_map(static fn (ReflectionProperty $p): string => $p->getName(), (new ReflectionClass(WikiPublishedArticle::class))->getProperties());
        self::assertSame(['pageId', 'spaceSlug', 'pageSlug', 'title', 'excerpt', 'updatedAt', 'routeParameters', 'url'], $properties);

        self::assertSame([], $search->search($this->scope(), 'Falcon'), 'the unpublished page body is never searched');
        self::assertSame([], $search->search($this->scope(), 'Codename'));
        // Audit ZEM-M1: a slug that appears only in private URLs is neither matched nor excerpted.
        self::assertSame([], $search->search($this->scope(), 'roadmap'));
        foreach ($search->search($this->scope(), 'widgets') as $hit) {
            self::assertStringNotContainsString('roadmap', $hit->excerpt);
            self::assertStringNotContainsString('/tools/wiki', $hit->excerpt);
            self::assertStringNotContainsString('TOOLS', $hit->excerpt);
        }
        // Each bypass form is scrubbed before matching: none of them is found.
        foreach (['secret%2Droadmap', 'www.app.example', 'app.example/tools', 'TOOLS/WIKI'] as $term) {
            self::assertSame([], $search->search($this->scope(), $term), $term);
        }
        // Audit ZEM-L1: a query below search_min_length (3) gives no hit.
        self::assertSame([], $search->search($this->scope(), 'wi'));
        self::assertSame([], $search->search($this->scope(), '   '));
        self::assertSame([], $search->search($this->scope(), 'widgets', 10, 'nope'));
        self::assertSame([], $search->search(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'owner-2'), 'widgets'));
        self::assertCount(1, $search->search($this->scope(), 'widgets', 1));
        self::assertCount(3, $search->search($this->scope(), 'widgets', 500, 'eng'));
        $foreign = $search->search(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'owner-9'), 'widgets');
        self::assertSame(['foreign-widgets'], array_map(static fn (WikiPublishedArticle $a): string => $a->pageSlug, $foreign));
        // The title pass alone fills a limit of one.
        self::assertCount(1, $search->search($this->scope(), 'faq', 1));
        // A title match comes first.
        self::assertSame('faq', $search->search($this->scope(), 'faq')[0]->pageSlug);
    }

    public function testPublicationOperationsCheckRightsVersionsAndAnnounce(): void
    {
        $ops = $this->ops();
        $ana = WikiUserRefs::fromUser($this->ana);
        $bob = WikiUserRefs::fromUser($this->bob);

        // Ops: Ana manages it; publish with the right version, then a repeat writes nothing.
        $ops->publishSpace($this->ops->getId(), $ana, 1);
        self::assertSame(['nowo_wiki.space.published:ops@2'], $this->heard);
        self::assertSame(2, $ops->publishSpace($this->ops->getId(), $ana)->version);
        self::assertCount(1, $this->heard);
        $this->expectFailure(fn (): WikiSpaceSnapshot => $ops->unpublishSpace($this->ops->getId(), $ana, 1), WikiSpaceVersionConflictException::class);
        self::assertFalse($ops->unpublishSpace($this->ops->getId(), $ana, 2)->isPublished());

        // Bob sees eng but may not manage it; he cannot see ops at all (not found).
        $this->expectFailure(fn (): WikiSpaceSnapshot => $ops->publishSpace($this->ops->getId(), $bob), WikiSpaceNotFoundException::class);
        $this->expectFailure(fn (): WikiSpaceSnapshot => $ops->unpublishSpace($this->eng->getId(), $bob), WikiSpaceAccessDeniedException::class);
        $this->expectFailure(fn (): WikiPagePublication => $ops->publishPage($this->secret->getId(), $bob), WikiSpaceAccessDeniedException::class);
        $this->expectFailure(static fn (): WikiSpaceSnapshot => $ops->publishSpace('00000000-0000-4000-8000-000000000000'), WikiSpaceNotFoundException::class);
        $this->expectFailure(static fn (): WikiPagePublication => $ops->publishPage('00000000-0000-4000-8000-000000000000'), WikiPageNotFoundException::class);

        // Pages: optimistic version, idempotent repeat.
        $state = $ops->pagePublication($this->secret->getId());
        self::assertFalse($state->isPublished());
        self::assertFalse($state->public);
        $this->expectFailure(fn (): WikiPagePublication => $ops->publishPage($this->secret->getId(), $ana, $state->version + 5), WikiPublishVersionConflictException::class);
        $published = $ops->publishPage($this->secret->getId(), $ana, $state->version);
        self::assertTrue($published->isPublished());
        self::assertTrue($published->public);
        self::assertSame($state->version + 1, $published->version);
        self::assertSame($published->version, $ops->publishPage($this->secret->getId(), $ana)->version);
        $unpublished = $ops->unpublishPage($this->secret->getId(), $ana, $published->version);
        self::assertFalse($unpublished->public);
        self::assertSame(['nowo_wiki.space.published:ops@2', 'nowo_wiki.space.unpublished:ops@3', 'nowo_wiki.page.published:secret-roadmap@' . $published->version, 'nowo_wiki.page.unpublished:secret-roadmap@' . $unpublished->version], $this->heard);

        // An archived space can be unpublished, never published (nor its pages).
        $this->wikiEm()->getConnection()->executeStatement("UPDATE wiki_spaces SET archived_at = '2026-01-01 00:00:00' WHERE id = ?", [$this->ops->getId()]);
        $this->expectFailure(fn (): WikiSpaceSnapshot => $ops->publishSpace($this->ops->getId()), WikiSpaceStateException::class);
        $opsPage = $this->page($this->eng, 'Elsewhere', 'x');
        $this->wikiEm()->getConnection()->executeStatement('UPDATE wiki_pages SET space_id = ? WHERE id = ?', [$this->ops->getId(), $opsPage->getId()]);
        $this->wikiEm()->clear();
        $this->expectFailure(static fn (): WikiPagePublication => $ops->publishPage($opsPage->getId()), WikiSpaceStateException::class);
        $this->wikiEm()->getConnection()->executeStatement("UPDATE wiki_spaces SET archived_at = NULL, purge_started_at = '2026-01-01 00:00:00' WHERE id = ?", [$this->ops->getId()]);
        $this->wikiEm()->clear();
        $this->expectFailure(fn (): WikiSpaceSnapshot => $ops->publishSpace($this->ops->getId()), WikiSpaceStateException::class);
        $this->expectFailure(static fn (): WikiPagePublication => $ops->publishPage($opsPage->getId()), WikiSpaceStateException::class);
    }

    /**
     * @param list<WikiPublishedArticle> $hits
     *
     * @return list<string>
     */
    private function sortedSlugs(array $hits): array
    {
        $slugs = array_map(static fn (WikiPublishedArticle $a): string => $a->pageSlug, $hits);
        sort($slugs);

        return $slugs;
    }

    /**
     * @param callable(): mixed $call
     * @param class-string $class
     */
    private function expectFailure(callable $call, string $class): void
    {
        try {
            $call();
            self::fail('Expected ' . $class);
        } catch (Throwable $exception) {
            self::assertInstanceOf($class, $exception);
        }
    }

    private function draft(string $title): WikiPage
    {
        $em   = $this->wikiEm();
        $page = new WikiPage($em->find(WikiSpace::class, $this->eng->getId()) ?? $this->eng, 'draft-notes', $title);
        $em->persist($page);
        $em->flush();

        return $page;
    }

    private function scope(): WikiPublishedScope
    {
        return new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'owner-1');
    }

    private function ops(): WikiPublicationOperationsInterface
    {
        $ops = self::getContainer()->get(WikiPublicationOperationsInterface::class);
        self::assertInstanceOf(WikiPublicationOperationsInterface::class, $ops);

        return $ops;
    }

    private function reader(): WikiPublishedReaderInterface
    {
        $reader = self::getContainer()->get(WikiPublishedReaderInterface::class);
        self::assertInstanceOf(WikiPublishedReaderInterface::class, $reader);

        return $reader;
    }
}
