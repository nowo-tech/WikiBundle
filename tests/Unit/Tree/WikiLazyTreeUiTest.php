<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tests\Unit\Tree;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Enum\WikiSpaceOwnerScope;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Tests\Stub\CallbackSpaceAccessChecker;
use Nowo\WikiBundle\Tests\Stub\TestUser;
use Nowo\WikiBundle\Tests\Support\FixedSpaceLocator;
use Nowo\WikiBundle\Tree\WikiLazyTree;
use Nowo\WikiBundle\Tree\WikiLazyTreeUi;
use PHPUnit\Framework\TestCase;

/**
 * 2.19 (WK-LAZY-TREE): the UiKit 2.89 keys of the lazy tree rows — the disclosure and loader of folded rows, the drag
 * keys per right and depth, the JSON row and the "more" row.
 */
final class WikiLazyTreeUiTest extends TestCase
{
    private WikiSpace $space;

    private WikiPage $a;

    private WikiPage $a1;

    private WikiPage $b;

    private int $checks = 0;

    protected function setUp(): void
    {
        $this->space = new WikiSpace('eng', 'Engineering', WikiSpaceOwnerScope::Team, 't1');
        $this->a     = $this->page('a', 'A');
        $this->a1    = $this->page('a1', 'A1');
        $this->a1->moveTo($this->a, 0);
        $this->b = $this->page('b', 'B');
        $this->b->setIcon('tabler:home');
    }

    public function testDecorateAddsTheLoaderOfFoldedRowsAndTheDragKeys(): void
    {
        $lazy  = new WikiLazyTree([['page' => $this->a, 'children' => [['page' => $this->a1, 'children' => []]]], ['page' => $this->b, 'children' => []]], [$this->a->getId() => true, $this->b->getId() => true], false);
        $nodes = [
            ['id' => $this->a->getId(), 'label' => 'A', 'children' => [['id' => $this->a1->getId(), 'label' => 'A1']]],
            ['id' => $this->b->getId(), 'label' => 'B'],
            ['id' => 'other', 'label' => 'Not a page'],
            ['label' => 'No id'],
        ];

        $out = $this->ui()->decorate(new TestUser(), $this->space, $nodes, $lazy, true, static fn (string $id): string => '/c?parent=' . $id);

        self::assertArrayNotHasKey('children_url', $out[0], 'rendered children: no loader');
        self::assertSame(['wiki_page' => ['inside', 'between']], $out[0]['drop']);
        self::assertTrue($out[0]['children'][0]['draggable']);
        self::assertTrue($out[1]['has_children']);
        self::assertSame('/c?parent=' . $this->b->getId(), $out[1]['children_url']);
        self::assertSame(['id' => 'other', 'label' => 'Not a page'], $out[2]);
        self::assertSame(['label' => 'No id'], $out[3]);
        self::assertSame(4, $this->checks, 'one check per target (the space, each page), memoised');
    }

    public function testDragKeysFollowTheRightsAndTheDepth(): void
    {
        $edit = [];
        $off  = ['draggable' => false, 'drag_kind' => WikiLazyTreeUi::DRAG_KIND, 'drop' => 'none'];
        self::assertSame($off, $this->ui()->dragKeys(new TestUser(), $this->space, $this->a, null, 1, false, $edit));
        self::assertSame($off, $this->ui(canEdit: false)->dragKeys(new TestUser(), $this->space, $this->a, null, 1, true, $edit));

        // At the depth limit nothing goes inside.
        $edit = [];
        self::assertSame(['draggable' => true, 'drag_kind' => 'wiki_page', 'drop' => ['wiki_page' => ['between']]], $this->ui(maxDepth: 2)->dragKeys(new TestUser(), $this->space, $this->a1, $this->a, 2, true, $edit));

        // The page editable, its parent not: not draggable, only inside.
        $edit = [];
        self::assertSame(['draggable' => false, 'drag_kind' => 'wiki_page', 'drop' => ['wiki_page' => ['inside']]], $this->ui(refuse: $this->a)->dragKeys(new TestUser(), $this->space, $this->a1, $this->a, 2, true, $edit));

        // Neither: no zone.
        $edit = [];
        self::assertSame(['draggable' => false, 'drag_kind' => 'wiki_page', 'drop' => 'none'], $this->ui(refuseAll: true)->dragKeys(new TestUser(), $this->space, $this->a1, $this->a, 2, true, $edit));
    }

    public function testTheJsonRowAndTheMoreRow(): void
    {
        $edit = [];
        $row  = $this->ui()->row(new TestUser(), $this->space, $this->b, $this->a, 2, true, '/p/b', null, false, false, $edit);
        self::assertSame(['id' => $this->b->getId(), 'label' => 'B', 'href' => '/p/b', 'itemAttr' => ['data-wiki-page-id' => $this->b->getId(), 'data-wiki-icon' => 'tabler:home'], 'actions' => false, 'draggable' => false, 'dragKind' => 'wiki_page', 'drop' => 'none'], $row);
        self::assertArrayNotHasKey('icon', $row);
        self::assertArrayNotHasKey('hasChildren', $row, 'no loader: no disclosure');

        $row = $this->ui()->row(new TestUser(), $this->space, $this->a1, $this->a, 2, false, '/p/a1', null, false, true, $edit);
        self::assertSame(['data-wiki-page-id' => $this->a1->getId()], $row['itemAttr']);
        self::assertSame(WikiLazyTreeUi::ACTIONS_KEY, $row['actions']);

        self::assertSame(['id' => 'more:' . $this->a->getId(), 'label' => 'More', 'href' => '/p/a', 'draggable' => false, 'drop' => 'none', 'actions' => false], $this->ui()->moreRow($this->a, 'More', '/p/a'));
    }

    private function ui(bool $canEdit = true, int $maxDepth = 10, ?WikiPage $refuse = null, bool $refuseAll = false): WikiLazyTreeUi
    {
        $checker = new CallbackSpaceAccessChecker(function (WikiAction $action, WikiSpace $space, ?WikiPage $page) use ($refuse, $refuseAll): bool {
            ++$this->checks;

            return !$refuseAll && (!$refuse instanceof WikiPage || $page !== $refuse);
        });
        $roles = $this->createStub(WikiAccessCheckerInterface::class);
        $roles->method('canEdit')->willReturn($canEdit);

        return new WikiLazyTreeUi(new WikiSpaceGuard(new FixedSpaceLocator($this->space), $checker), $roles, $maxDepth);
    }

    private function page(string $slug, string $title): WikiPage
    {
        return new WikiPage($this->space, $slug, $title);
    }
}
