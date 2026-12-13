<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Database;

use Doctrine\ORM\EntityManager;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\AllowlistIconResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullPageResolver;
use Nowo\MilkdownEditorBundle\Markdown\Resolver\NullUserResolver;
use Nowo\WikiBundle\Controller\WikiManageController;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiPageRevision;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Event\WikiEvents;
use Nowo\WikiBundle\Event\WikiSpaceAccessCheckEvent;
use Nowo\WikiBundle\Markdown\Milkdown\MilkdownWikiMarkdownRenderer;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessCheckerInterface;
use Nowo\WikiBundle\Port\WikiUserRefs;
use Nowo\WikiBundle\Published\WikiPrivatePathPatterns;
use Nowo\WikiBundle\Published\WikiPublicationOperations;
use Nowo\WikiBundle\Published\WikiPublishedArticle;
use Nowo\WikiBundle\Published\WikiPublishedArticleSearch;
use Nowo\WikiBundle\Published\WikiPublishedLinkScrubber;
use Nowo\WikiBundle\Published\WikiPublishedOwnerIdScopeResolver;
use Nowo\WikiBundle\Published\WikiPublishedPages;
use Nowo\WikiBundle\Published\WikiPublishedScope;
use Nowo\WikiBundle\Published\WikiPublishedUrls;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiSpaceRepository;
use Nowo\WikiBundle\Service\WikiPageNotFoundException;
use Nowo\WikiBundle\Service\WikiSearchService;
use Nowo\WikiBundle\Space\WikiSpaceLifecycleAction;
use Nowo\WikiBundle\Space\WikiSpaceNotFoundException;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\RecordingLogger;
use Nowo\WikiBundle\Tests\Support\WikiTestDatabase;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_map;
use function str_repeat;
use function sys_get_temp_dir;

/**
 * 2.3 (spec 005): the publication operations on SQLite and — through WIKI_TEST_DATABASE_URL — MySQL, MariaDB and
 * PostgreSQL, without an event deferral (events at once after the commit), a row deleted between the access check and
 * the lock (not found, nothing written), and the public rule in SQL (look-alike owner ids, pages over the renderer's
 * limits match on their title only).
 */
final class WikiPublishedSpacesTest extends TestCase
{
    private EntityManager $em;

    private EventDispatcher $dispatcher;

    private WikiSpace $kb;

    private TestUserEntity $author;

    /** @var list<string> */
    private array $heard = [];

    protected function setUp(): void
    {
        $this->em         = WikiTestDatabase::create(publishedSpaces: true);
        $this->dispatcher = new EventDispatcher();
        $this->author     = new TestUserEntity('u-author');
        $this->kb         = new WikiSpace('kb', 'KB', WikiSpaceOwnerScope::Team, 'team-1');
        $this->em->persist($this->author);
        $this->em->persist($this->kb);
        $this->em->flush();
        foreach ([WikiEvents::SPACE_PUBLISHED, WikiEvents::PAGE_PUBLISHED] as $name) {
            $this->dispatcher->addListener($name, function () use ($name): void {
                $this->heard[] = $name;
            });
        }
    }

    public function testOperationsAnnounceAtOnceWithoutDeferralAndLog(): void
    {
        $logger = new RecordingLogger();
        $ops    = $this->ops($logger);
        $page   = $this->page('faq', 'FAQ', 'Answers.');

        self::assertTrue($ops->publishSpace($this->kb->getId())->isPublished());
        self::assertTrue($ops->publishPage($page->getId())->public);
        self::assertSame([WikiEvents::SPACE_PUBLISHED, WikiEvents::PAGE_PUBLISHED], $this->heard);
        self::assertNotEmpty($logger->records);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM wiki_pages WHERE published_at IS NOT NULL'));
    }

    public function testARowDeletedAfterTheAccessCheckIsNotFound(): void
    {
        $ops  = $this->ops();
        $page = $this->page('gone', 'Gone', 'x');
        $ana  = WikiUserRefs::fromUser(new TestUser('u-ana', 'ana'));
        $this->dispatcher->addListener(WikiEvents::SPACE_ACCESS_CHECK, function (WikiSpaceAccessCheckEvent $event) use ($page): void {
            $connection = $this->em->getConnection();
            if ($event->action === WikiSpaceLifecycleAction::PublishPage) {
                $connection->executeStatement('DELETE FROM wiki_page_revisions WHERE page_id = ?', [$page->getId()]);
                $connection->executeStatement('DELETE FROM wiki_pages WHERE id = ?', [$page->getId()]);
            } else {
                $connection->executeStatement('DELETE FROM wiki_pages');
                $connection->executeStatement('DELETE FROM wiki_spaces WHERE id = ?', [$event->space->id]);
            }
        });

        try {
            $ops->publishPage($page->getId(), $ana);
            self::fail('Expected not found.');
        } catch (WikiPageNotFoundException) {
            self::addToAssertionCount(1);
        }
        try {
            $ops->publishSpace($this->kb->getId(), $ana);
            self::fail('Expected not found.');
        } catch (WikiSpaceNotFoundException) {
            self::addToAssertionCount(1);
        }
        self::assertSame([], $this->heard);
    }

    public function testPublicRuleInSqlAndPagesOverTheLimitsMatchOnTheirTitleOnly(): void
    {
        $ops = $this->ops();
        $ops->publishSpace($this->kb->getId());
        $long  = $this->page('long', 'Long page', str_repeat('widget ', 20));
        $short = $this->page('widgets', 'Widgets', 'All about them.');
        $ops->publishPage($long->getId());
        $ops->publishPage($short->getId());
        // A look-alike owner id (another case) never reads team-1's spaces, whatever the collation.
        $pages = new WikiPublishedPages($this->em);
        self::assertSame([], $pages->spaces(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'TEAM-1')));
        self::assertNull($pages->space(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'TEAM-1'), 'kb'));
        self::assertNull($pages->space(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'team-1'), 'KB'));
        self::assertNull($pages->page($this->kb, 'WIDGETS'));
        self::assertNull($pages->fresh($this->kb, '00000000-0000-4000-8000-000000000000'));
        self::assertSame($short->getId(), $pages->fresh($this->kb, $short->getId())?->getId());
        self::assertSame([], $pages->pagesByIds(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'TEAM-1'), [$short->getId()]));

        $renderer = new MilkdownWikiMarkdownRenderer(['max_input_length' => 40], new NullPageResolver(), new NullUserResolver(), new AllowlistIconResolver('/i.svg', []));
        $urls     = new WikiPublishedUrls(new WikiPublishedOwnerIdScopeResolver());
        $private  = new RouteCollection();
        $private->add('private_page', new Route('/tools/wiki/spaces/{spaceSlug}/pages/{pageSlug}', ['_controller' => WikiManageController::class . '::pageView']));
        $scrubber = new WikiPublishedLinkScrubber($pages, $urls, new WikiPrivatePathPatterns(new Router(new ClosureLoader(), static fn (): RouteCollection => $private), sys_get_temp_dir() . '/wiki-none'));
        $search   = new WikiPublishedArticleSearch($pages, new WikiSearchService($this->em), $urls, $scrubber, $renderer);
        $hits     = $search->search(new WikiPublishedScope(WikiSpaceOwnerScope::Team, 'team-1'), 'widget');
        self::assertSame(['widgets'], array_map(static fn (WikiPublishedArticle $hit): string => $hit->pageSlug, $hits), 'the long page matches only in its body, which is over the limits');
        self::assertNull($hits[0]->url);
    }

    private function ops(?RecordingLogger $logger = null): WikiPublicationOperations
    {
        $checker = new class implements WikiSpaceAccessCheckerInterface {
            public function isGranted(UserInterface $user, WikiAction $action, WikiSpace $space, ?WikiPage $page = null): bool
            {
                return true;
            }
        };

        return new WikiPublicationOperations(
            new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0),
            new DoctrineOrmWikiSpaceRepository($this->em),
            new DoctrineOrmWikiPageRepository($this->em),
            $checker,
            $this->dispatcher,
            null,
            $logger ?? new RecordingLogger(),
        );
    }

    private function page(string $slug, string $title, string $markdown): WikiPage
    {
        $page     = new WikiPage($this->kb, $slug, $title);
        $revision = new WikiPageRevision($page, 1, '<p>' . $markdown . '</p>', $this->author, $markdown);
        $page->setCurrentRevision($revision);
        $this->em->persist($page);
        $this->em->persist($revision);
        $this->em->flush();

        return $page;
    }
}
