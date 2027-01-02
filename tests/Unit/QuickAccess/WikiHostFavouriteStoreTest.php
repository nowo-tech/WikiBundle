<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\QuickAccess;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\WikiBundle\Controller\WikiFavouriteController;
use Nowo\WikiBundle\Doctrine\WikiMetadataListener;
use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Interchange\Json\WikiImportUrls;
use Nowo\WikiBundle\LinkPicker\WikiTenantPathsLinkTenantResolver;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Port\Internal\WikiSpaceAccessResolverInterface;
use Nowo\WikiBundle\QuickAccess\FavouriteAddResult;
use Nowo\WikiBundle\QuickAccess\WikiFavouriteResult;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccess;
use Nowo\WikiBundle\QuickAccess\WikiQuickAccessStore;
use Nowo\WikiBundle\QuickAccess\WikiReadablePageLink;
use Nowo\WikiBundle\QuickAccess\WikiReadableSpaces;
use Nowo\WikiBundle\QuickAccess\WikiViewerScope;
use Nowo\WikiBundle\Repository\DoctrineOrmWikiPageRepository;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Stub\TestUserEntity;
use Nowo\WikiBundle\Tests\Support\FixedSpaceLocator;
use Nowo\WikiBundle\Tests\Support\InMemoryFavouriteStore;
use Nowo\WikiBundle\Tests\Support\SqliteWikiEntityManager;
use Nowo\WikiBundle\Tests\Support\WikiControllerContainerBuilder;
use Nowo\WikiBundle\Transaction\WikiConflictAnswer;
use Nowo\WikiBundle\Transaction\WikiTransactionRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_map;
use function array_slice;
use function count;
use function in_array;
use function json_decode;

/**
 * 2.18 (#601): a host favourite store (`favourites.store`): the kit hands it add() with `favourites.max` plus the
 * viewer's hidden favourites as the limit and remove() by page id, lists the section in the store's order through the
 * read rule, keeps the toggle's answers and JSON, never writes its own table (the deprecated list is empty), still
 * erases and exports the rows left in it (audit ZVV-M1), and the schema of that configuration keeps that table only
 * while it exists (audit ZVV-L1).
 */
final class WikiHostFavouriteStoreTest extends TestCase
{
    private EntityManager $em;

    private WikiSpace $space;

    private InMemoryFavouriteStore $host;

    /** @var list<string> page slugs the checker hides */
    private array $hidden = [];

    protected function setUp(): void
    {
        $this->em    = SqliteWikiEntityManager::create();
        $this->space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 't');
        $this->em->persist($this->space);
        $this->em->flush();
        $this->host = new InMemoryFavouriteStore();
    }

    public function testAddAndRemoveGoToTheHostStoreWithTheLimit(): void
    {
        [$a, $b, $c, $hidden] = [$this->page('a'), $this->page('b'), $this->page('c'), $this->page('hidden')];
        $this->hidden         = ['hidden'];
        // Two favourites the viewer cannot read now: a hidden page and a page that is gone.
        $this->host->ids['u-1'] = [$hidden->getId(), '00000000-0000-4000-8000-000000000000'];
        $quick                  = $this->quick(max: 2);

        self::assertSame(WikiFavouriteResult::Added, $quick->setFavourite($this->scope(), $a, true));
        self::assertSame(['add', 'u-1', $a->getId(), 4], $this->host->calls[0]);
        self::assertSame(WikiFavouriteResult::Unchanged, $quick->setFavourite($this->scope(), $a, true));
        self::assertSame(WikiFavouriteResult::Added, $quick->setFavourite($this->scope(), $b, true));
        // Still max + the two hidden ones: only readable favourites count toward max.
        self::assertSame(['add', 'u-1', $b->getId(), 4], $this->host->calls[1]);
        self::assertSame(WikiFavouriteResult::LimitReached, $quick->setFavourite($this->scope(), $c, true));
        // The store's own outcomes map to the toggle's.
        $this->host->answer = FavouriteAddResult::AlreadyFavourite;
        self::assertSame(WikiFavouriteResult::Unchanged, $quick->setFavourite($this->scope(), $c, true));

        self::assertSame(WikiFavouriteResult::Removed, $quick->setFavourite($this->scope(), $b, false));
        self::assertSame(['remove', 'u-1', $b->getId()], $this->host->calls[4]);
        self::assertSame(WikiFavouriteResult::Unchanged, $quick->setFavourite($this->scope(), $b, false));
        self::assertTrue($quick->isFavourite(new TestUser('u-1'), $a));
        self::assertFalse($quick->isFavourite(new TestUser('u-1'), $b));

        // The sidebar's remove item: by page id, through the host store (no row-id fallback).
        $calls = count($this->host->calls);
        $quick->removeFavouriteById(new TestUser('u-1'), $hidden->getId());
        $quick->removeFavouriteById(new TestUser('u-1'), '11111111-1111-4111-8111-111111111111');
        self::assertSame([['remove', 'u-1', $hidden->getId()], ['remove', 'u-1', '11111111-1111-4111-8111-111111111111']], array_slice($this->host->calls, $calls));
        $quick->removeFavouriteById(new TestUserEntity(''), $a->getId());
        self::assertCount($calls + 2, $this->host->calls);
    }

    public function testTheSectionFollowsTheStoresOrderThroughTheReadRule(): void
    {
        [$a, $b, $c, $hidden]   = [$this->page('a'), $this->page('b'), $this->page('c'), $this->page('hidden')];
        $this->hidden           = ['hidden'];
        $this->host->ids['u-1'] = [$c->getId(), $hidden->getId(), $a->getId(), 'gone', $b->getId()];

        $links = $this->quick()->favouriteLinks($this->scope());
        self::assertSame(['c', 'a', 'b'], array_map(static fn (WikiReadablePageLink $link): string => $link->title, $links));
        self::assertSame('/wiki/eng/c', $links[0]->url);
        self::assertSame(['c', 'a'], array_map(static fn (WikiReadablePageLink $link): string => $link->title, $this->quick(shown: 2)->favouriteLinks($this->scope())));
        // The deprecated entity list never reads the kit's table with a host store.
        self::assertSame([], $this->quick()->favourites($this->scope()));
        self::assertSame([], $this->quick(enabled: false)->favouriteLinks($this->scope()));
        self::assertSame([], $this->quick()->favouriteLinks($this->scope(new TestUserEntity(''))));
    }

    public function testTheToggleAnswersAndJsonAreUnchanged(): void
    {
        $page  = $this->page('welcome');
        $other = $this->page('other');
        $quick = $this->quick(max: 1);
        $roles = $this->createStub(WikiAccessCheckerInterface::class);
        $roles->method('canList')->willReturn(true);
        $controller = new WikiFavouriteController(
            new WikiSpaceGuard(new FixedSpaceLocator($this->space), $this->checker()),
            new DoctrineOrmWikiPageRepository($this->em),
            $roles,
            ['page_view' => ['name' => 'nowo_wiki_page_view', 'path' => '/p'], 'index' => ['name' => 'nowo_wiki_index', 'path' => '/w']],
            $quick,
            $this->spaces(),
            new WikiConflictAnswer(),
        );
        $container = WikiControllerContainerBuilder::bind($controller, new TestUser('u-1'));
        $post      = static function (WikiPage $target, string $favourite) use ($container): Request {
            $request = Request::create('/favourite', 'POST', ['_token' => WikiControllerContainerBuilder::csrfToken($container, WikiFavouriteController::tokenId($target)), 'favourite' => $favourite]);
            $request->headers->set('Accept', 'application/json');

            return $request;
        };

        self::assertSame(['favourite' => true, 'result' => 'added'], json_decode((string) $controller->toggle($post($page, '1'), 'eng', 'welcome')->getContent(), true));
        self::assertSame(['favourite' => true, 'result' => 'unchanged'], json_decode((string) $controller->toggle($post($page, '1'), 'eng', 'welcome')->getContent(), true));
        $full = $controller->toggle($post($other, '1'), 'eng', 'other');
        self::assertSame(422, $full->getStatusCode());
        self::assertSame(['error' => 'limit_reached'], json_decode((string) $full->getContent(), true));
        self::assertSame(['favourite' => false, 'result' => 'removed'], json_decode((string) $controller->toggle($post($page, '0'), 'eng', 'welcome')->getContent(), true));

        $remove = Request::create('/remove', 'POST', ['_token' => WikiControllerContainerBuilder::csrfToken($container, WikiFavouriteController::REMOVE_TOKEN_ID)]);
        $remove->headers->set('Accept', 'application/json');
        self::assertSame(['result' => 'done'], json_decode((string) $controller->remove($remove, $other->getId())->getContent(), true));
        self::assertSame(['remove', 'u-1', $other->getId()], $this->host->calls[count($this->host->calls) - 1]);
    }

    /**
     * Audit ZVV-M1: the person's erasure and export with a host store still cover the kit's favourites table while it
     * exists (rows written before the switch); another person's rows stay.
     */
    public function testErasureAndExportCoverTheKitTableWithAHostStore(): void
    {
        $page   = $this->page('a');
        $other  = $this->page('b');
        $runner = new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0);
        (new WikiQuickAccessStore($runner))->favouriteStore()->add('u-1', $page->getId(), 10);
        (new WikiQuickAccessStore($runner))->favouriteStore()->add('u-2', $other->getId(), 10);
        // The store as a host-store configuration builds it (WikiExtensionQuickAccessTest): the same service.
        $store = new WikiQuickAccessStore($runner);
        $store->recordVisit($page, 'u-1', 10, 90);

        $export = $store->exportUser('u-1');
        self::assertCount(1, $export['favourites']);
        self::assertSame($page->getId(), $export['favourites'][0]['page_id']);
        self::assertCount(1, $export['visits']);
        self::assertSame(2, $store->eraseUser('u-1'));
        self::assertSame(['favourites' => [], 'visits' => []], $store->exportUser('u-1'));
        self::assertSame([$other->getId()], $this->em->getConnection()->fetchFirstColumn('SELECT page_id FROM wiki_page_favourites'));

        // Once the table is dropped by hand (UPGRADING), only the visits are the kit's.
        $this->em->getConnection()->executeStatement('DROP TABLE wiki_page_favourites');
        $store->recordVisit($page, 'u-1', 10, 90);
        self::assertSame([], $store->exportUser('u-1')['favourites']);
        self::assertSame(1, $store->eraseUser('u-1'));
    }

    /**
     * The listener as WikiExtension configures it with a host store (`$favouritesEnabled` false, `$favouritesHostStore`
     * true: see WikiExtensionQuickAccessTest). Audit ZVV-L1: an existing favourites table stays in the generated schema
     * (no DROP TABLE in a diff); a database without it gets none.
     */
    public function testTheSchemaOfAHostStoreKeepsAnExistingFavouritesTable(): void
    {
        $listener = new WikiMetadataListener('wiki_spaces', 'wiki_pages', 'wiki_page_revisions', TestUserEntity::class, favouritesEnabled: false, recentsEnabled: true, favouritesHostStore: true);
        $schema   = (new SchemaTool($this->em))->getSchemaFromMetadata($this->em->getMetadataFactory()->getAllMetadata());
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($this->em, $schema));
        self::assertTrue($schema->hasTable('wiki_page_favourites'));
        self::assertTrue($schema->hasTable('wiki_page_visits'));

        $this->em->getConnection()->executeStatement('DROP TABLE wiki_page_favourites');
        $schema = (new SchemaTool($this->em))->getSchemaFromMetadata($this->em->getMetadataFactory()->getAllMetadata());
        $listener->postGenerateSchema(new GenerateSchemaEventArgs($this->em, $schema));
        self::assertFalse($schema->hasTable('wiki_page_favourites'));

        // Favourites off (no host store): the table leaves the schema, as before 2.18.
        $this->em->getConnection()->executeStatement('CREATE TABLE wiki_page_favourites (id VARCHAR(36) NOT NULL PRIMARY KEY)');
        $schema = (new SchemaTool($this->em))->getSchemaFromMetadata($this->em->getMetadataFactory()->getAllMetadata());
        (new WikiMetadataListener('wiki_spaces', 'wiki_pages', 'wiki_page_revisions', TestUserEntity::class, favouritesEnabled: false, recentsEnabled: true))->postGenerateSchema(new GenerateSchemaEventArgs($this->em, $schema));
        self::assertFalse($schema->hasTable('wiki_page_favourites'));
    }

    private function quick(int $max = 10, int $shown = 10, bool $enabled = true): WikiQuickAccess
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name, array $parameters): string => '/wiki/' . $parameters['spaceSlug'] . '/' . $parameters['pageSlug']);

        return new WikiQuickAccess(
            new WikiQuickAccessStore(new WikiTransactionRunner($this->em, backoffBaseMilliseconds: 0)),
            ['enabled' => $enabled, 'max' => $max, 'shown' => $shown],
            ['enabled' => false, 'keep' => 20, 'shown' => 8, 'retention_days' => 90],
            null,
            $this->host,
            $this->spaces(),
            new WikiImportUrls($router, ['page_view' => ['name' => 'nowo_wiki_page_view', 'path' => '/p']]),
            true,
        );
    }

    private function scope(?object $viewer = null): WikiViewerScope
    {
        return $this->spaces()->forView($viewer ?? new TestUser('u-1'), $this->space);
    }

    private function spaces(): WikiReadableSpaces
    {
        $roles = $this->createStub(WikiAccessCheckerInterface::class);
        $roles->method('canList')->willReturn(true);
        $resolver = $this->createStub(WikiSpaceAccessResolverInterface::class);
        $resolver->method('listSpacesForUser')->willReturn([$this->space]);

        return new WikiReadableSpaces($roles, $resolver, $this->checker(), new WikiTenantPathsLinkTenantResolver());
    }

    private function checker(): CallbackSpaceAccessChecker
    {
        return new CallbackSpaceAccessChecker(fn (WikiAction $action, WikiSpace $space, ?WikiPage $page): bool => !$page instanceof WikiPage || !in_array($page->getSlug(), $this->hidden, true));
    }

    private function page(string $slug): WikiPage
    {
        $page = new WikiPage($this->space, $slug, $slug);
        $this->em->persist($page);
        $this->em->flush();

        return $page;
    }
}
