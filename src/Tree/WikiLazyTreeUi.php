<?php

declare(strict_types=1);

namespace Nowo\WikiBundle\Tree;

use Nowo\WikiBundle\Entity\WikiPage;
use Nowo\WikiBundle\Entity\WikiSpace;
use Nowo\WikiBundle\Enum\WikiAction;
use Nowo\WikiBundle\Port\Internal\WikiAccessCheckerInterface;
use Nowo\WikiBundle\Security\WikiSpaceGuard;
use Nowo\WikiBundle\Ui\WikiPageFactory;
use Nowo\WikiBundle\ValueObject\WikiSpaceIcon;
use Symfony\Component\Security\Core\User\UserInterface;

use function is_array;
use function is_string;
use function str_starts_with;

/**
 * 2.19 (`tree.lazy`): the UiKit 2.89 keys of the page tree rows — on the server-rendered rows
 * ({@see self::decorate()}: `has_children` / `children_url` for a row whose children are not rendered, and the drag
 * keys) and on the JSON rows of `tree/children` ({@see self::row()}).
 *
 * Drag keys (Beacon point 5): `drag_kind: wiki_page`; `draggable` with Edit on the page **and** on its parent (the space
 * at the top level), the rule of the Move form; `drop: {wiki_page: [...]}` with `inside` only with Edit on the row and
 * its level + 1 ≤ `tree.max_depth`, `between` only with Edit on the row's parent; neither is `none`. A tree the person
 * may not move in gets `draggable: false` and `drop: none` on every row. The server judges every move again.
 *
 * The rights are asked for the loaded rows only, once per page and call (the map is the caller's, local to one request).
 *
 * @internal
 */
final readonly class WikiLazyTreeUi
{
    /** The rows' `drag_kind`. */
    public const DRAG_KIND = 'wiki_page';

    /** The `lazy_actions` key of a row with the tree menu. */
    public const ACTIONS_KEY = 'page';

    /** The tree partial's `lazy_actions` map (the «…» button of the JSON rows). */
    public const LAZY_ACTIONS = [self::ACTIONS_KEY => '@NowoWikiBundle/manage/_tree_menu_lazy.html.twig'];

    /** The id prefix of the "more" row of a cut branch. */
    public const MORE_PREFIX = 'more:';

    public function __construct(
        private WikiSpaceGuard $guard,
        private WikiAccessCheckerInterface $roles,
        private int $maxDepth = 10,
    ) {
    }

    /**
     * The server-rendered UiKit nodes ({@see WikiPageFactory::uiTree()}) with the 2.89 keys.
     *
     * @param list<array<string, mixed>> $nodes
     * @param callable(string): string $childrenUrl the `tree/children` address of a page id
     *
     * @return list<array<string, mixed>>
     */
    public function decorate(UserInterface $user, WikiSpace $space, array $nodes, WikiLazyTree $lazy, bool $movable, callable $childrenUrl): array
    {
        $pages = [];
        $index = static function (array $tree) use (&$index, &$pages): void {
            foreach ($tree as $node) {
                $pages[$node['page']->getId()] = $node['page'];
                /** @var list<array{page: WikiPage, children: list<mixed>}> $children */
                $children = $node['children'];
                $index($children);
            }
        };
        $index($lazy->tree);
        $edit = [];
        $walk = function (array $nodes, int $level, ?WikiPage $parent) use (&$walk, &$edit, $user, $space, $lazy, $movable, $childrenUrl, $pages): array {
            $out = [];
            foreach ($nodes as $node) {
                $id   = is_string($node['id'] ?? null) ? $node['id'] : '';
                $page = $pages[$id] ?? null;
                if (!$page instanceof WikiPage) {
                    $out[] = $node;

                    continue;
                }
                /** @var list<array<string, mixed>> $children */
                $children = is_array($node['children'] ?? null) ? $node['children'] : [];
                if ($children !== []) {
                    $node['children'] = $walk($children, $level + 1, $page);
                } elseif (isset($lazy->parents[$id])) {
                    // Readable children exist and are not rendered: the partial prints the disclosure and the loader.
                    $node['has_children'] = true;
                    $node['children_url'] = $childrenUrl($id);
                }
                $out[] = $this->dragKeys($user, $space, $page, $parent, $level, $movable, $edit) + $node;
            }

            return $out;
        };

        return $walk($nodes, 1, null);
    }

    /**
     * One JSON row of `tree/children` (camelCase keys, the UiKit 2.89 lazy contract). The title is text, the icon an
     * emoji (`icon`) or, for a `<prefix>:<name>` icon, `itemAttr.data-wiki-icon` (drawn by wiki.js).
     *
     * @param array<string, bool> $edit the call's rights map
     *
     * @return array<string, mixed>
     */
    public function row(UserInterface $user, WikiSpace $space, WikiPage $page, WikiPage $parent, int $level, bool $hasChildren, string $href, ?string $childrenUrl, bool $movable, bool $menu, array &$edit): array
    {
        $icon     = $page->getIcon();
        $emoji    = is_string($icon) && str_starts_with($icon, 'emoji:') ? WikiSpaceIcon::emojiOf($icon) : null;
        $itemAttr = ['data-wiki-page-id' => $page->getId()];
        if (is_string($icon) && $icon !== '') {
            // The stored value: the "Change icon" dialog opens with it, and wiki.js draws a `<prefix>:<name>` icon.
            $itemAttr['data-wiki-icon'] = $icon;
        }
        $keys = $this->dragKeys($user, $space, $page, $parent, $level, $movable, $edit);
        $row  = [
            'id'       => $page->getId(),
            'label'    => $page->getTitle(),
            'href'     => $href,
            'itemAttr' => $itemAttr,
            'actions'  => $menu ? self::ACTIONS_KEY : false,
        ];
        if ($emoji !== null) {
            $row['icon'] = $emoji;
        }
        if ($hasChildren && $childrenUrl !== null) {
            $row['hasChildren'] = true;
            $row['childrenUrl'] = $childrenUrl;
        }

        return $row + ['draggable' => $keys['draggable'], 'dragKind' => $keys['drag_kind'], 'drop' => $keys['drop']];
    }

    /**
     * The "more" row after a cut branch: a link to the parent page (which lists every readable child).
     *
     * @return array<string, mixed>
     */
    public function moreRow(WikiPage $parent, string $label, string $href): array
    {
        return ['id' => self::MORE_PREFIX . $parent->getId(), 'label' => $label, 'href' => $href, 'draggable' => false, 'drop' => 'none', 'actions' => false];
    }

    /**
     * The drag keys of a row.
     *
     * @param array<string, bool> $edit the call's rights map (page id, or '' for the space => Edit)
     *
     * @return array{draggable: bool, drag_kind: string, drop: array<string, list<string>>|string}
     */
    public function dragKeys(UserInterface $user, WikiSpace $space, WikiPage $page, ?WikiPage $parent, int $level, bool $movable, array &$edit): array
    {
        if (!$movable || !$this->roles->canEdit($user)) {
            return ['draggable' => false, 'drag_kind' => self::DRAG_KIND, 'drop' => 'none'];
        }
        $can = function (?WikiPage $target) use (&$edit, $user, $space): bool {
            $key = $target?->getId() ?? '';

            return $edit[$key] ??= $this->guard->isGranted($user, WikiAction::Edit, $space, $target);
        };
        $onPage   = $can($page);
        $onParent = $can($parent);
        $zones    = [];
        if ($onPage && $level + 1 <= $this->maxDepth) {
            $zones[] = 'inside';
        }
        if ($onParent) {
            $zones[] = 'between';
        }

        return ['draggable' => $onPage && $onParent, 'drag_kind' => self::DRAG_KIND, 'drop' => $zones === [] ? 'none' : [self::DRAG_KIND => $zones]];
    }
}
