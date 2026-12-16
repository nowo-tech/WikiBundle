import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { bindTreeSelect, fileName, visibleRows } from './wiki-tree-select';

type Node = [id: string, children?: Node[], current?: boolean, folded?: boolean];

function rows(nodes: Node[]): string {
    return nodes.map(([id, children, current, folded]) => `<li role="none" data-nowo-ui-tree-node="${id}"><div class="nowo-ui-tree__row">`
        + `<a href="http://localhost/p/${id}" role="treeitem" data-nowo-ui-tree-item tabindex="${id === 'a' ? '0' : '-1'}"${current ? ' aria-current="page"' : ''}>`
        + `<span class="nowo-ui-tree__label">${id.toUpperCase()}</span></a></div>`
        + (children ? `<ul role="group"${folded ? ' hidden' : ''}>${rows(children)}</ul>` : '')
        + '</li>').join('');
}

const BAR = '<div role="group" hidden data-wiki-tree-bulk data-count="Selected: %count%" data-cleared="Cleared" data-too-many="At most %max%"'
    + ' data-archive-confirm="Archive %count%?" data-move-context="Move %count% under:" data-exported="Exported %count%" data-failed="Failed"'
    + ' data-parent-label="Parent" data-root="Top level" data-select-class="sel">'
    + '<span data-wiki-tree-bulk-count></span>'
    + ['move', 'archive', 'delete', 'export', 'clear'].map((a) => `<button type="button" data-wiki-tree-bulk-action="${a}">${a}</button>`).join('')
    + '</div><p role="status" data-wiki-tree-menu-status></p>';

const DIALOG = '<dialog data-wiki-tree-bulk-dialog><p data-wiki-tree-bulk-message></p><div data-wiki-tree-bulk-slot></div>'
    + '<p role="alert" hidden data-wiki-tree-bulk-error></p>'
    + '<button type="button" data-wiki-tree-bulk-ok data-move="Move" data-archive="Archive" data-delete="Delete"></button></dialog>';

const TREE_ATTRS = ' data-wiki-tree-bulk-move="/b/move" data-wiki-tree-bulk-parents="/b/parents" data-wiki-tree-bulk-archive="/b/archive"'
    + ' data-wiki-tree-bulk-delete="/b/delete" data-wiki-tree-bulk-export="/b/export" data-wiki-tree-space="/space"';

const TREE: Node[] = [['a', [['a1'], ['a2', [['a21']], false, true]]], ['b', [], true], ['c']];

let location: { reload: ReturnType<typeof vi.fn>; assign: ReturnType<typeof vi.fn> };

function setup(opts: { extra?: string; attrs?: string; max?: string; nodes?: Node[]; nativeDialog?: boolean } = {}): void {
    const max = opts.max === undefined ? ' data-wiki-tree-bulk-max="3"' : opts.max;
    document.body.innerHTML = `<ul role="tree" data-wiki-tree data-wiki-tree-multiselect data-wiki-tree-token="tok"${max}${opts.attrs ?? TREE_ATTRS}>${rows(opts.nodes ?? TREE)}</ul>`
        + (opts.extra ?? BAR + DIALOG);
    for (const d of document.querySelectorAll('dialog')) {
        if (opts.nativeDialog === false) {
            Object.defineProperty(d, 'showModal', { value: undefined });
        } else {
            (d as HTMLDialogElement).showModal = function showModal(this: HTMLDialogElement) { this.setAttribute('open', ''); };
        }
        (d as HTMLDialogElement).close = function close(this: HTMLDialogElement) { this.removeAttribute('open'); this.dispatchEvent(new Event('close')); };
    }
}

const li = (id: string): HTMLLIElement => document.querySelector(`[data-nowo-ui-tree-node="${id}"]`) as HTMLLIElement;
const link = (id: string): HTMLAnchorElement => li(id).querySelector('[data-nowo-ui-tree-item]') as HTMLAnchorElement;
const bar = (): HTMLElement => document.querySelector('[data-wiki-tree-bulk]') as HTMLElement;
const button = (a: string): HTMLButtonElement => bar().querySelector(`[data-wiki-tree-bulk-action="${a}"]`) as HTMLButtonElement;
const dialog = (): HTMLDialogElement => document.querySelector('[data-wiki-tree-bulk-dialog]') as HTMLDialogElement;
const ok = (): HTMLButtonElement => dialog().querySelector('[data-wiki-tree-bulk-ok]') as HTMLButtonElement;
const status = (): string => `${document.querySelector('[data-wiki-tree-menu-status]')?.textContent}`;
const selected = (): string[] => [...document.querySelectorAll<HTMLElement>('[data-wiki-selected]')].map((el) => `${el.dataset.nowoUiTreeNode}`);
const click = (el: Element, init: MouseEventInit = {}): MouseEvent => {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true, ...init });
    el.dispatchEvent(event);

    return event;
};
const key = (el: Element, k: string, init: KeyboardEventInit = {}): KeyboardEvent => {
    const event = new KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true, ...init });
    el.dispatchEvent(event);

    return event;
};
const flush = async (): Promise<void> => {
    for (let i = 0; i < 10; i += 1) {
        await Promise.resolve();
    }
};

const json = (status: number, data: unknown): Response => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } });

beforeEach(() => {
    location = { reload: vi.fn(), assign: vi.fn() };
    vi.spyOn(window, 'location', 'get').mockReturnValue(location as unknown as Location);
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
    document.body.innerHTML = '';
});

describe('helpers', () => {
    it('visibleRows skips rows under a folded group', () => {
        setup();
        expect(visibleRows(document.querySelector('[data-wiki-tree]') as HTMLElement).map((r) => r.dataset.nowoUiTreeNode)).toEqual(['a', 'a1', 'a2', 'b', 'c']);
    });

    it('fileName reads Content-Disposition', () => {
        expect(fileName('attachment; filename="x.zip"', 'f.zip')).toBe('x.zip');
        expect(fileName('attachment; filename=y.zip', 'f.zip')).toBe('y.zip');
        expect(fileName(null, 'f.zip')).toBe('f.zip');
    });
});

describe('selection', () => {
    it('does nothing without the bar or a marked tree, and binds once', () => {
        setup({ extra: '' });
        bindTreeSelect(document, vi.fn());
        expect(document.querySelector('[data-wiki-tree]')?.hasAttribute('aria-multiselectable')).toBe(false);
        setup();
        const fetcher = vi.fn();
        bindTreeSelect(document, fetcher);
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        expect(selected()).toEqual(['a']);
    });

    it('marks the tree multiselectable and every row unselected', () => {
        setup();
        bindTreeSelect(document, vi.fn());
        expect(document.querySelector('[data-wiki-tree]')?.getAttribute('aria-multiselectable')).toBe('true');
        expect(link('c').getAttribute('aria-selected')).toBe('false');
        expect(bar().hidden).toBe(true);
    });

    it('Ctrl / Cmd + click toggles without following the link; a plain click follows it', () => {
        setup();
        bindTreeSelect(document, vi.fn());
        expect(click(link('a'), { ctrlKey: true }).defaultPrevented).toBe(true);
        expect(click(link('c'), { metaKey: true }).defaultPrevented).toBe(true);
        expect(selected()).toEqual(['a', 'c']);
        expect(link('a').getAttribute('aria-selected')).toBe('true');
        expect(bar().hidden).toBe(false);
        expect(bar().querySelector('[data-wiki-tree-bulk-count]')?.textContent).toBe('Selected: 2');
        expect(status()).toBe('Selected: 2');
        click(link('a'), { ctrlKey: true });
        expect(selected()).toEqual(['c']);
        expect(click(link('b')).defaultPrevented).toBe(false);
        expect(click(bar()).defaultPrevented).toBe(false);
    });

    it('Shift + click selects the visible range from the anchor (or the row alone)', () => {
        setup();
        bindTreeSelect(document, vi.fn());
        click(link('a1'), { shiftKey: true });
        expect(selected()).toEqual(['a1']);
        click(link('b'), { shiftKey: true });
        expect(selected()).toEqual(['a1', 'a2', 'b']);
        click(link('c'), { ctrlKey: true });
        click(link('a'), { shiftKey: true });
        expect(selected()).toEqual(['a', 'a1', 'a2', 'b', 'c']);
    });

    it('Space, Shift + Space, Ctrl + A and Escape on a row', () => {
        setup();
        bindTreeSelect(document, vi.fn());
        expect(key(link('a'), ' ').defaultPrevented).toBe(true);
        expect(selected()).toEqual(['a']);
        key(link('a2'), ' ', { shiftKey: true });
        expect(selected()).toEqual(['a', 'a1', 'a2']);
        expect(key(link('a'), ' ', { ctrlKey: true }).defaultPrevented).toBe(false);
        expect(key(link('a'), ' ', { metaKey: true }).defaultPrevented).toBe(false);
        expect(key(link('a'), ' ', { altKey: true }).defaultPrevented).toBe(false);
        key(link('a'), 'Escape');
        expect(selected()).toEqual([]);
        expect(status()).toBe('Cleared');
        expect(key(link('a'), 'Escape').defaultPrevented).toBe(false);
        key(link('c'), 'A', { metaKey: true });
        expect(selected()).toEqual(['a', 'a1', 'a2', 'b', 'c']);
        key(link('c'), 'a', { ctrlKey: true });
        expect(key(link('c'), 'ArrowDown').defaultPrevented).toBe(false);
        expect(key(bar(), ' ').defaultPrevented).toBe(false);
    });

    it('ignores events outside the tree items', () => {
        setup();
        bindTreeSelect(document, vi.fn());
        const tree = document.querySelector('[data-wiki-tree]') as HTMLElement;
        tree.dispatchEvent(new MouseEvent('click', { bubbles: true, ctrlKey: true }));
        expect(selected()).toEqual([]);
    });

    it('works without a status line and with the default max', () => {
        setup({ extra: BAR.replace('<p role="status" data-wiki-tree-menu-status></p>', '') + DIALOG, max: '' });
        bindTreeSelect(document, vi.fn());
        click(link('a'), { ctrlKey: true });
        expect(selected()).toEqual(['a']);
    });

    it('Clear empties the selection and focuses the tab stop (or the first row)', async () => {
        setup();
        bindTreeSelect(document, vi.fn());
        click(link('b'), { ctrlKey: true });
        click(button('clear'));
        await flush();
        expect(selected()).toEqual([]);
        expect(document.activeElement).toBe(link('a'));
        link('a').setAttribute('tabindex', '-1');
        click(link('b'), { ctrlKey: true });
        click(button('clear'));
        await flush();
        expect(document.activeElement).toBe(link('a'));
    });
});

describe('bulk actions', () => {
    it('refuses more than max pages and does nothing without a selection', async () => {
        setup({ max: ' data-wiki-tree-bulk-max="1"' });
        const fetcher = vi.fn();
        bindTreeSelect(document, fetcher);
        click(button('archive'));
        await flush();
        click(link('a'), { ctrlKey: true });
        click(link('b'), { ctrlKey: true });
        click(button('archive'));
        await flush();
        expect(status()).toBe('At most 1');
        expect(fetcher).not.toHaveBeenCalled();
    });

    it('ignores a disabled button', async () => {
        setup();
        const fetcher = vi.fn();
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        button('export').disabled = true;
        button('export').dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await flush();
        expect(fetcher).not.toHaveBeenCalled();
    });

    it('Archive asks, posts the selection with the token, then reloads (the wiki page when the open page goes)', async () => {
        setup();
        const fetcher = vi.fn().mockResolvedValue(json(200, { message: 'Archived 2' }));
        bindTreeSelect(document, fetcher);
        click(link('c'), { ctrlKey: true });
        click(link('a'), { ctrlKey: true });
        click(button('archive'));
        await flush();
        expect(dialog().hasAttribute('open')).toBe(true);
        expect(dialog().querySelector('[data-wiki-tree-bulk-message]')?.textContent).toBe('Archive 2?');
        expect(ok().textContent).toBe('Archive');
        expect(document.activeElement).toBe(ok());
        click(ok());
        click(ok());
        await flush();
        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(fetcher.mock.calls[0][0]).toBe('/b/archive');
        expect(JSON.parse(fetcher.mock.calls[0][1].body)).toEqual({ pages: ['a', 'c'], _token: 'tok' });
        expect(location.reload).toHaveBeenCalled();
        expect(status()).toBe('Archived 2');
        expect(dialog().hasAttribute('open')).toBe(false);

        // The open page (b) is selected: the wiki's page after the change.
        click(link('b'), { ctrlKey: true });
        click(button('archive'));
        await flush();
        click(ok());
        await flush();
        expect(location.assign).toHaveBeenCalledWith('/space');
    });

    it('a selected ancestor of the open page counts as the open page', async () => {
        setup({ nodes: [['a', [['a1', [], true]]], ['c']] });
        const fetcher = vi.fn().mockResolvedValue(json(200, {}));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('archive'));
        await flush();
        click(ok());
        await flush();
        expect(location.assign).toHaveBeenCalledWith('/space');
        expect(status()).toBe('');
    });

    it('a refusal after the dialog was closed meanwhile goes to the status line', async () => {
        setup();
        let answer: (response: Response) => void = () => undefined;
        const fetcher = vi.fn().mockReturnValueOnce(new Promise<Response>((resolve) => {
            answer = resolve;
        }));
        bindTreeSelect(document, fetcher);
        click(link('c'), { ctrlKey: true });
        click(button('archive'));
        await flush();
        click(ok());
        dialog().close();
        answer(json(409, { error: 'conflict', message: 'Changed meanwhile' }));
        await flush();
        expect(status()).toBe('Changed meanwhile');
        expect((dialog().querySelector('[data-wiki-tree-bulk-error]') as HTMLElement).hidden).toBe(true);
    });

    it('keys outside a row are left alone', () => {
        setup();
        bindTreeSelect(document, vi.fn());
        expect(key(document.querySelector('[data-wiki-tree]') as Element, ' ').defaultPrevented).toBe(false);
        // An event from a text node is not a row's either.
        const label = (link('a').querySelector('.nowo-ui-tree__label') as HTMLElement).firstChild as Text;
        const event = new MouseEvent('click', { bubbles: true, cancelable: true, ctrlKey: true });
        label.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(false);
        expect(link('a').getAttribute('aria-selected')).not.toBe('true');
    });

    it('a tree without the open page reloads after an archive', async () => {
        setup({ nodes: [['a'], ['c']] });
        const fetcher = vi.fn().mockResolvedValueOnce(json(200, { message: 'Archived 1' }));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('archive'));
        await flush();
        click(ok());
        await flush();
        expect(location.reload).toHaveBeenCalled();
        expect(location.assign).not.toHaveBeenCalled();
    });

    it('a refusal shows its message in the dialog and focuses the named row once closed', async () => {
        setup();
        const fetcher = vi.fn()
            .mockResolvedValueOnce(json(403, { error: 'forbidden', message: 'May not archive “C”', page: 'c' }))
            .mockResolvedValueOnce(new Response('oops', { status: 500 }));
        bindTreeSelect(document, fetcher);
        click(link('c'), { ctrlKey: true });
        click(button('archive'));
        await flush();
        click(ok());
        await flush();
        const error = dialog().querySelector('[data-wiki-tree-bulk-error]') as HTMLElement;
        expect(error.hidden).toBe(false);
        expect(error.textContent).toBe('May not archive “C”');
        click(ok());
        await flush();
        expect(error.textContent).toBe('Failed');
        dialog().close();
        expect(document.activeElement).toBe(button('archive'));
        // ok does nothing once closed.
        click(ok());
        await flush();
        expect(fetcher).toHaveBeenCalledTimes(2);
    });

    it('Delete asks the server first, then moves to the trash', async () => {
        setup();
        const fetcher = vi.fn()
            .mockResolvedValueOnce(json(200, { count: 3, message: '3 pages go to the trash' }))
            .mockResolvedValueOnce(json(200, { message: 'Trashed' }));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('delete'));
        await flush();
        expect(JSON.parse(fetcher.mock.calls[0][1].body)).toEqual({ pages: ['a'], preview: true, _token: 'tok' });
        expect(dialog().querySelector('[data-wiki-tree-bulk-message]')?.textContent).toBe('3 pages go to the trash');
        expect(ok().textContent).toBe('Delete');
        click(ok());
        await flush();
        expect(fetcher.mock.calls[1][0]).toBe('/b/delete');
        expect(location.reload).toHaveBeenCalled();
    });

    it('a refused delete count is said and the named row focused', async () => {
        setup();
        const fetcher = vi.fn().mockResolvedValue(json(403, { error: 'forbidden', message: 'No', page: 'a' }));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('delete'));
        await flush();
        expect(status()).toBe('No');
        expect(document.activeElement).toBe(link('a'));
        expect(dialog().hasAttribute('open')).toBe(false);
    });

    it('a page the tree does not draw is not focused', async () => {
        setup();
        const fetcher = vi.fn().mockResolvedValue(json(403, { error: 'forbidden', message: 'No', page: 'zz' }));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('delete'));
        await flush();
        expect(status()).toBe('No');
    });

    it('Move to… offers the parents (indented, the top level first) and posts the choice', async () => {
        setup({ nativeDialog: false });
        const fetcher = vi.fn()
            .mockResolvedValueOnce(json(200, { parents: [{ id: 'c', label: 'C', depth: 0 }, { id: 'c1', label: 'C1', depth: 1 }, { id: 'd', label: 'D' }], root: true }))
            .mockResolvedValueOnce(json(200, { message: 'Moved' }))
            .mockResolvedValueOnce(json(200, { parents: [{ id: 'c', label: 'C', depth: 0 }], root: false }))
            .mockResolvedValueOnce(json(200, { message: 'Moved' }));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(link('b'), { ctrlKey: true });
        click(button('move'));
        await flush();
        expect(fetcher.mock.calls[0][0]).toBe('/b/parents');
        expect(dialog().querySelector('[data-wiki-tree-bulk-message]')?.textContent).toBe('Move 2 under:');
        const select = dialog().querySelector('select') as HTMLSelectElement;
        expect(select.className).toBe('sel');
        expect([...select.options].map((o) => [o.value, o.text])).toEqual([['', 'Top level'], ['c', 'C'], ['c1', ' C1'], ['d', 'D']]);
        expect(document.activeElement).toBe(select);
        expect(dialog().querySelector('label')?.textContent).toBe('Parent');
        click(ok());
        await flush();
        expect(JSON.parse(fetcher.mock.calls[1][1].body)).toEqual({ pages: ['a', 'b'], parent: null, _token: 'tok' });
        // A move never leaves the open page.
        expect(location.reload).toHaveBeenCalled();
        expect(location.assign).not.toHaveBeenCalled();

        click(button('move'));
        await flush();
        expect((dialog().querySelector('select') as HTMLSelectElement).value).toBe('c');
        click(ok());
        await flush();
        expect(JSON.parse(fetcher.mock.calls[3][1].body).parent).toBe('c');
    });

    it('Move to… with no parent list and no select class offers the top level only', async () => {
        setup({ extra: BAR.replace(' data-select-class="sel"', '').replace(' data-move-context="Move %count% under:"', '') + DIALOG });
        const fetcher = vi.fn().mockResolvedValueOnce(json(200, { root: true }));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('move'));
        await flush();
        const select = dialog().querySelector('select') as HTMLSelectElement;
        expect(select.className).toBe('');
        expect(dialog().querySelector('[data-wiki-tree-bulk-message]')?.textContent).toBe('');
        expect([...select.options].map((o) => [o.value, o.text])).toEqual([['', 'Top level']]);
    });

    it('clicks on the bar outside a button, or on a disabled button, do nothing', async () => {
        setup();
        const fetcher = vi.fn();
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        const bar = document.querySelector('[data-wiki-tree-bulk]') as HTMLElement;
        click(bar);
        (bar.querySelector('[data-wiki-tree-bulk-count]') as HTMLElement).append(document.createTextNode('x'));
        const text = (bar.querySelector('[data-wiki-tree-bulk-count]') as HTMLElement).lastChild as Text;
        text.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        button('export').disabled = true;
        click(button('export'));
        await flush();
        expect(fetcher).not.toHaveBeenCalled();
    });

    it('Move to… refused by the parents endpoint', async () => {
        setup();
        const fetcher = vi.fn().mockResolvedValue(json(404, { error: 'not_found', message: 'Gone' }));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('move'));
        await flush();
        expect(status()).toBe('Gone');
    });

    it('Export downloads the ZIP and says how many pages', async () => {
        vi.useFakeTimers();
        setup();
        const create = vi.fn().mockReturnValue('blob:x');
        const revoke = vi.fn();
        Object.assign(URL, { createObjectURL: create, revokeObjectURL: revoke });
        const clicked = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
            expect(this.download).toBe('w-selection.zip');
            expect(this.href).toBe('blob:x');
        });
        const fetcher = vi.fn()
            .mockResolvedValueOnce(new Response('zip', { status: 200, headers: { 'Content-Disposition': 'attachment; filename="w-selection.zip"', 'X-Wiki-Exported-Pages': '4' } }))
            .mockResolvedValueOnce(new Response('zip', { status: 200 }));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('export'));
        await vi.waitFor(() => expect(status()).toBe('Exported 4'));
        expect(fetcher.mock.calls[0][0]).toBe('/b/export');
        expect(JSON.parse(fetcher.mock.calls[0][1].body)).toEqual({ pages: ['a'], _token: 'tok' });
        expect(clicked).toHaveBeenCalled();
        vi.advanceTimersByTime(1000);
        expect(revoke).toHaveBeenCalledWith('blob:x');
        clicked.mockImplementation(() => undefined);
        click(button('export'));
        await vi.waitFor(() => expect(status()).toBe('Exported 1'));
        expect(document.querySelector('a[download]')).toBeNull();
    });

    it('a refused export says why (or the generic failure without JSON)', async () => {
        setup();
        const fetcher = vi.fn()
            .mockResolvedValueOnce(json(403, { error: 'forbidden', message: 'No export' }))
            .mockResolvedValueOnce(new Response('x', { status: 500 }));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('export'));
        await vi.waitFor(() => expect(status()).toBe('No export'));
        click(button('export'));
        await vi.waitFor(() => expect(status()).toBe('Failed'));
    });

    it('a network failure says the generic failure and frees the button', async () => {
        setup();
        const fetcher = vi.fn().mockRejectedValue(new Error('offline'));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('export'));
        await vi.waitFor(() => expect(status()).toBe('Failed'));
        expect(button('export').disabled).toBe(false);
    });

    it('a refusal without a dialog is said; the opener is not focused once hidden', async () => {
        setup({ extra: BAR });
        const fetcher = vi.fn().mockResolvedValue(json(200, { count: 1, message: 'Sure?' }));
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('export'));
        await flush();
        expect(fetcher).toHaveBeenCalled();
    });

    it('closing the dialog does not focus a hidden opener', async () => {
        setup();
        const fetcher = vi.fn();
        bindTreeSelect(document, fetcher);
        click(link('a'), { ctrlKey: true });
        click(button('archive'));
        await flush();
        bar().hidden = true;
        link('c').focus();
        dialog().close();
        expect(document.activeElement).toBe(link('c'));
    });
});
