import { afterEach, describe, expect, it, vi } from 'vitest';
import { applyTreeMove, drawLazyIcons, LAST_INDEX, planTreeMove } from './wiki';
import { allowedItems, bindTreeMenu, editHref, hasMark, watchLazyRows } from './wiki-tree-menu';

/**
 * 2.19 (tree.lazy): the wiki scripts on rows UiKit (>= 2.89) builds from the JSON of tree/children — the menu marks of
 * the tree root, the Edit address, the icons, moves into an unloaded branch, and the observer that runs them.
 */

/** A server row (`marks` on the row) or a JSON row (`lazy`: the «…» clone of the lazy_actions template). */
function row(id: string, opts: { lazy?: boolean; icon?: string; href?: string; group?: 'loaded' | 'unloaded' | 'none'; children?: string } = {}): string {
    const { lazy = false, icon, href = `/p/${id}`, group = 'none', children = '' } = opts;
    const button = lazy
        ? '<button type="button" tabindex="-1" hidden data-wiki-tree-menu-more data-wiki-lazy-menu>…</button>'
        : '<button type="button" tabindex="-1" hidden data-wiki-tree-menu-more>…</button>';
    const attrs = icon !== undefined ? ` data-wiki-icon="${icon}"` : '';
    const marks = lazy ? '' : ' data-wiki-menu-edit="1"';
    const list = group === 'none' ? '' : `<ul role="group" id="g-${id}"${group === 'unloaded' ? ' data-nowo-ui-tree-children-url="/c?parent=' + id + '"' : ''} hidden>${children}</ul>`;

    return `<li role="none" data-nowo-ui-tree-node="${id}"${marks}${attrs}><div class="nowo-ui-tree__row">`
        + `<a href="${href}" role="treeitem" data-nowo-ui-tree-item tabindex="-1"${group !== 'none' ? ` aria-expanded="false" aria-owns="g-${id}"` : ''}><span data-nowo-ui-tree-label>${id.toUpperCase()}</span></a>`
        + `${button}</div>${list}</li>`;
}

function tree(inner: string, attrs = ''): HTMLElement {
    document.body.innerHTML = `<ul id="t" role="tree" data-wiki-tree data-wiki-tree-lazy ${attrs}>${inner}</ul>`
        + '<div role="menu" hidden data-wiki-tree-menu data-failed="Failed">'
        + ['open', 'edit', 'rename', 'icon', 'copy'].map((i) => `<button type="button" role="menuitem" tabindex="-1" hidden data-wiki-tree-menu-item="${i}">${i}</button>`).join('')
        + '</div><p role="status" data-wiki-tree-menu-status></p>'
        + '<dialog data-wiki-tree-icon-dialog><p data-wiki-tree-icon-context data-template="Page “%title%”"></p>'
        + '<template data-wiki-tree-icon-template><form><input type="text" name="form[icon]"></form></template>'
        + '<div data-wiki-tree-icon-slot></div><p hidden data-wiki-tree-icon-error></p></dialog>';
    const dialog = document.querySelector('dialog') as HTMLDialogElement;
    dialog.showModal = function showModal(this: HTMLDialogElement) { this.setAttribute('open', ''); };

    return document.getElementById('t')!;
}

const li = (id: string): HTMLLIElement => document.querySelector(`[data-nowo-ui-tree-node="${id}"]`) as HTMLLIElement;
const link = (id: string): HTMLAnchorElement => li(id).querySelector('[data-nowo-ui-tree-item]') as HTMLAnchorElement;
const flush = (): Promise<void> => new Promise((r) => setTimeout(r, 0));

afterEach(() => {
    document.body.innerHTML = '';
    vi.restoreAllMocks();
});

describe('menu marks of JSON rows', () => {
    it('reads the marks and the edit address from the tree root', () => {
        tree(row('s') + row('j', { lazy: true }) + row('h', { lazy: true, href: '#' }), 'data-wiki-tree-lazy-marks="data-wiki-menu-edit data-wiki-edit-href" data-wiki-tree-lazy-edit-suffix="/edit"');

        expect(hasMark(li('s'), 'data-wiki-menu-edit')).toBe(true);
        expect(hasMark(li('s'), 'data-wiki-menu-icon')).toBe(false);
        expect(hasMark(li('j'), 'data-wiki-menu-edit')).toBe(true);
        expect(hasMark(li('j'), 'data-wiki-menu-icon')).toBe(false);
        expect(hasMark(li('j'), 'data-wiki-edit-href')).toBe(true);
        expect(editHref(li('j'))).toBe('/p/j/edit');
        expect(hasMark(li('h'), 'data-wiki-edit-href'), 'no real link, no Edit').toBe(false);
        expect(editHref(li('s'))).toBeNull();
        li('s').setAttribute('data-wiki-edit-href', '/own/edit');
        expect(editHref(li('s'))).toBe('/own/edit');
        link('j').removeAttribute('href');
        expect(editHref(li('j')), 'a row link without an address').toBeNull();
        link('j').remove();
        expect(editHref(li('j')), 'a row without its link').toBeNull();
        expect(allowedItems(li('j'), ['open', 'edit', 'rename', 'copy'])).toContain('rename');
    });

    it('a JSON row of a tree without marks offers nothing', () => {
        tree(row('j', { lazy: true }));

        expect(hasMark(li('j'), 'data-wiki-menu-edit')).toBe(false);
        expect(editHref(li('j'))).toBeNull();
        expect(allowedItems(li('j'), ['open', 'edit', 'rename', 'copy'])).toEqual([]);
    });

    it('Edit goes to the JSON row’s edit form and the icon dialog opens empty without an icon', async () => {
        tree(row('j', { lazy: true }), 'data-wiki-tree-token="tok" data-wiki-tree-icon="/t/icon" data-wiki-tree-lazy-marks="data-wiki-menu-edit data-wiki-menu-icon data-wiki-edit-href" data-wiki-tree-lazy-edit-suffix="/edit"');
        const assign = vi.fn();
        Object.defineProperty(window, 'location', { configurable: true, value: { ...window.location, assign } });
        bindTreeMenu(document, vi.fn<typeof fetch>());
        link('j').dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }));
        (document.querySelector('[data-wiki-tree-menu-item="edit"]') as HTMLElement).click();
        expect(assign).toHaveBeenCalledWith('/p/j/edit');

        link('j').dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true }));
        (document.querySelector('[data-wiki-tree-menu-item="icon"]') as HTMLElement).click();
        await flush();
        expect((document.querySelector('input[name="form[icon]"]') as HTMLInputElement).value).toBe('');
    });
});

describe('watchLazyRows', () => {
    it('runs on added rows only, and not without a lazy tree or MutationObserver', async () => {
        const root = tree(row('a'));
        const onRows = vi.fn();
        const observer = watchLazyRows(document, onRows);
        expect(observer).not.toBeNull();

        root.insertAdjacentHTML('beforeend', '<li role="none">not a node</li>');
        await flush();
        expect(onRows).not.toHaveBeenCalled();
        root.insertAdjacentHTML('beforeend', row('b'));
        await flush();
        expect(onRows).toHaveBeenCalledTimes(1);
        const wrapper = document.createElement('div');
        wrapper.innerHTML = row('c');
        li('a').append(wrapper);
        await flush();
        expect(onRows).toHaveBeenCalledTimes(2);
        root.append(document.createTextNode('text'));
        await flush();
        expect(onRows).toHaveBeenCalledTimes(2);
        observer?.disconnect();

        document.body.innerHTML = '<ul data-wiki-tree></ul>';
        expect(watchLazyRows(document, onRows)).toBeNull();
        tree(row('a'));
        const view = document.defaultView as Window & { MutationObserver?: typeof MutationObserver };
        const saved = view.MutationObserver;
        Object.defineProperty(view, 'MutationObserver', { configurable: true, value: undefined });
        expect(watchLazyRows(document, onRows)).toBeNull();
        Object.defineProperty(view, 'MutationObserver', { configurable: true, value: saved });
    });
});

describe('drawLazyIcons', () => {
    it('draws tabler and bootstrap icons of the set, nothing else', () => {
        const root = tree(row('t', { icon: 'tabler:home' }) + row('b', { icon: 'bi:star' }) + row('e', { icon: 'emoji:x' }) + row('n', { icon: 'Bad Value' }) + row('d', { icon: 'tabler:done' }), 'data-wiki-icon-set="tabler-icons"');
        link('d').insertAdjacentHTML('afterbegin', '<span class="nowo-ui-tree__icon">✓</span>');

        drawLazyIcons(root);

        expect(link('t').querySelector('.nowo-wiki-page-icon i')?.className).toBe('ti ti-home');
        expect(link('t').firstElementChild?.className).toBe('nowo-wiki-page-icon');
        expect(link('b').querySelector('.nowo-wiki-page-icon')).toBeNull();
        expect(link('e').querySelector('.nowo-wiki-page-icon')).toBeNull();
        expect(link('n').querySelector('.nowo-wiki-page-icon')).toBeNull();
        expect(link('d').querySelector('.nowo-wiki-page-icon')).toBeNull();

        root.dataset.wikiIconSet = 'bootstrap-icons';
        drawLazyIcons(root);
        expect(link('b').querySelector('.nowo-wiki-page-icon i')?.className).toBe('bi bi-star');
        expect(link('t').querySelectorAll('.nowo-wiki-page-icon'), 'drawn once').toHaveLength(1);

        delete root.dataset.wikiIconSet;
        li('e').querySelector('[data-nowo-ui-tree-item]')!.remove();
        expect(() => drawLazyIcons(root)).not.toThrow();
    });

    it('bindWikiTree draws the icons of rows added later', async () => {
        const root = tree(row('a'), 'data-wiki-icon-set="tabler-icons" data-wiki-tree-move="/move" data-wiki-tree-token="tok"');
        // The module binds the document on import (once per document): a fresh copy binds this one.
        vi.resetModules();
        const fresh = await import('./wiki');
        fresh.bindWikiTree(document);
        root.insertAdjacentHTML('beforeend', row('n', { icon: 'tabler:bolt', lazy: true }));
        await flush();

        expect(link('n').querySelector('i')?.className).toBe('ti ti-bolt');
    });
});

describe('moves into an unloaded branch', () => {
    it('go last, and the row leaves the view with the focus on the parent', () => {
        const root = tree(row('p', { group: 'unloaded' }) + row('l', { group: 'loaded', children: row('l1') }) + row('x') + row('y'));

        expect(planTreeMove(root, { id: 'x', targetId: 'p', position: 'inside' })?.index).toBe(LAST_INDEX);
        expect(planTreeMove(root, { id: 'x', targetId: 'l', position: 'inside' })?.index).toBe(1);
        const plan = planTreeMove(root, { id: 'x', direction: 'in' });
        expect(plan?.parent).toBe(li('l'));
        const into = planTreeMove(root, { id: 'l', direction: 'in' });
        expect(into?.parent).toBe(li('p'));
        expect(into?.index).toBe(LAST_INDEX);

        applyTreeMove(root, planTreeMove(root, { id: 'y', targetId: 'p', position: 'inside' })!);
        expect(document.querySelector('[data-nowo-ui-tree-node="y"]')).toBeNull();
        expect(document.activeElement).toBe(link('p'));
        expect(link('p').tabIndex).toBe(0);
    });
});
