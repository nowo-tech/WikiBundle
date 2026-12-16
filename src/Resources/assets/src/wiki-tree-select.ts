/**
 * 2.12.0 (`tree.multi_select`): multi-select in the page tree and the bulk actions on the selection.
 *
 * A tree marked `data-wiki-tree-multiselect` (the server adds it with at least one bulk action the person may take)
 * becomes `aria-multiselectable`; every row link carries `aria-selected`.
 *
 * - Pointer: Ctrl / ⌘ + click toggles a row, Shift + click selects the range from the last toggled row (neither
 *   follows the link). A plain click still opens the page.
 * - Keyboard, on a row: Space toggles it, Shift + Space selects the range, Ctrl / ⌘ + A selects every visible row,
 *   Escape clears the selection. The arrows, Home / End and type-ahead stay the tree's (UiKit).
 * - The bulk bar (`[data-wiki-tree-bulk]`, a labelled group) shows the count and the actions the server rendered:
 *   Move to… (the parents the bulk parents endpoint offers), Archive and Delete (behind the bulk dialog; Delete first
 *   asks the server how many pages go to the trash), Export (a ZIP download) and Clear. Each change is said in the
 *   tree menu's polite status line.
 * - Every request posts the page ids with the tree's CSRF token; the server checks every page again and refuses the
 *   whole action (naming the first page the person may not act on: that row gets the focus). After a change the page
 *   is drawn again (the wiki's page when the open page was archived or deleted).
 */
import { postTree } from './wiki-tree-menu';

const ITEM = '[data-nowo-ui-tree-item]';
const NODE = '[data-nowo-ui-tree-node]';

export type BulkAction = 'move' | 'archive' | 'delete' | 'export';

interface BulkAnswer {
    message?: string;
    error?: string;
    page?: string;
    count?: number;
    parents?: { id: string; label: string; depth?: number }[];
    root?: boolean;
}

const bound = new WeakSet<HTMLElement>();

const nodeOf = (el: Element): HTMLLIElement | null => el.closest<HTMLLIElement>(NODE);

/** The rows of the tree a person can see (no folded ancestor), in document order. */
export function visibleRows(tree: HTMLElement): HTMLLIElement[] {
    return [...tree.querySelectorAll<HTMLLIElement>(NODE)].filter((row) => {
        for (let el: HTMLElement | null = row.parentElement; el !== null && el !== tree; el = el.parentElement) {
            if (el.hidden) {
                return false;
            }
        }

        return true;
    });
}

const linkOf = (row: HTMLLIElement): HTMLElement | null => row.querySelector<HTMLElement>(`:scope > .nowo-ui-tree__row > ${ITEM}`);

/** The file name of a Content-Disposition header (the fallback without one). */
export function fileName(disposition: string | null, fallback: string): string {
    const match = /filename="?([^";]+)"?/i.exec(disposition ?? '');

    return match ? match[1] : fallback;
}

/**
 * Binds the multi-select of every marked tree of the document (once per tree).
 *
 * @param doc - The document.
 * @param fetcher - fetch (tests pass their own).
 */
export function bindTreeSelect(doc: Document = document, fetcher: typeof fetch = fetch): void {
    const bar = doc.querySelector<HTMLElement>('[data-wiki-tree-bulk]');
    const tree = doc.querySelector<HTMLElement>('[data-wiki-tree][data-wiki-tree-multiselect]');
    if (!bar || !tree || bound.has(tree)) {
        return;
    }
    bound.add(tree);
    const view = doc.defaultView as Window;
    const status = doc.querySelector<HTMLElement>('[data-wiki-tree-menu-status]');
    const dialog = doc.querySelector<HTMLDialogElement>('[data-wiki-tree-bulk-dialog]');
    const count = bar.querySelector<HTMLElement>('[data-wiki-tree-bulk-count]') as HTMLElement;
    const max = Number(tree.dataset.wikiTreeBulkMax ?? '100');
    const token = `${tree.dataset.wikiTreeToken}`;
    const selected = new Set<string>();
    let anchor: string | null = null;

    tree.setAttribute('aria-multiselectable', 'true');

    const text = (key: string, n: number): string => `${bar.dataset[key] ?? ''}`.replace('%count%', String(n)).replace('%max%', String(max));
    const say = (message: string): void => {
        if (status) {
            status.textContent = message;
        }
    };

    const render = (): void => {
        for (const row of tree.querySelectorAll<HTMLLIElement>(NODE)) {
            const on = selected.has(`${row.dataset.nowoUiTreeNode}`);
            row.toggleAttribute('data-wiki-selected', on);
            linkOf(row)?.setAttribute('aria-selected', on ? 'true' : 'false');
        }
        bar.hidden = selected.size === 0;
        count.textContent = text('count', selected.size);
    };

    const changed = (): void => {
        render();
        say(selected.size === 0 ? text('cleared', 0) : text('count', selected.size));
    };

    const toggle = (row: HTMLLIElement): void => {
        const id = `${row.dataset.nowoUiTreeNode}`;
        if (!selected.delete(id)) {
            selected.add(id);
        }
        anchor = id;
        changed();
    };

    const range = (row: HTMLLIElement): void => {
        const rows = visibleRows(tree);
        const to = rows.indexOf(row);
        const fromRow = rows.findIndex((r) => r.dataset.nowoUiTreeNode === anchor);
        const from = fromRow === -1 ? to : fromRow;
        for (const r of rows.slice(Math.min(from, to), Math.max(from, to) + 1)) {
            selected.add(`${r.dataset.nowoUiTreeNode}`);
        }
        anchor ??= `${row.dataset.nowoUiTreeNode}`;
        changed();
    };

    const clear = (): void => {
        selected.clear();
        anchor = null;
        changed();
    };

    const rowOf = (target: EventTarget | null): HTMLLIElement | null => {
        const link = target instanceof Element ? target.closest<HTMLElement>(ITEM) : null;

        return link !== null && tree.contains(link) ? nodeOf(link) : null;
    };

    tree.addEventListener('click', (event) => {
        const row = rowOf(event.target);
        if (!row || !(event.ctrlKey || event.metaKey || event.shiftKey)) {
            return;
        }
        event.preventDefault();
        linkOf(row)?.focus();
        if (event.shiftKey) {
            range(row);
        } else {
            toggle(row);
        }
    });

    tree.addEventListener('keydown', (event) => {
        const row = rowOf(event.target);
        if (!row) {
            return;
        }
        if (event.key === ' ' && !event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
            if (event.shiftKey) {
                range(row);
            } else {
                toggle(row);
            }
        } else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'a') {
            event.preventDefault();
            visibleRows(tree).forEach((r) => selected.add(`${r.dataset.nowoUiTreeNode}`));
            changed();
        } else if (event.key === 'Escape' && selected.size > 0) {
            event.preventDefault();
            clear();
        }
    });

    /** The selection still in the tree, in tree order. */
    const ids = (): string[] => [...tree.querySelectorAll<HTMLLIElement>(NODE)]
        .map((row) => `${row.dataset.nowoUiTreeNode}`)
        .filter((id) => selected.has(id));

    const currentSelected = (): boolean => {
        const current = tree.querySelector<HTMLElement>(`${ITEM}[aria-current="page"]`);
        const row = current ? nodeOf(current) : null;
        // A row always sits in a list of the tree, so it has a parent element.
        for (let r = row; r !== null; r = nodeOf(r.parentElement as Element)) {
            if (selected.has(`${r.dataset.nowoUiTreeNode}`)) {
                return true;
            }
        }

        return false;
    };

    /** A refusal: its message, and the focus on the named row. */
    const refused = (data: BulkAnswer, fail: (message: string) => void): void => {
        fail(data.message ?? `${bar.dataset.failed}`);
        const row = data.page ? tree.querySelector<HTMLLIElement>(`${NODE}[data-nowo-ui-tree-node="${CSS.escape(data.page)}"]`) : null;
        if (row && !dialog?.open) {
            linkOf(row)?.focus();
        }
    };

    const after = (data: BulkAnswer, leave: boolean): void => {
        say(`${data.message ?? ''}`);
        if (leave) {
            view.location.assign(`${tree.dataset.wikiTreeSpace}`);
        } else {
            view.location.reload();
        }
    };

    const url = (action: string): string => `${tree.dataset[`wikiTreeBulk${action[0].toUpperCase()}${action.slice(1)}`]}`;

    // The bulk dialog: a sentence, for Move the parent field, and the action's button.
    let confirmed: (() => Promise<void>) | null = null;
    let opener: HTMLElement | null = null;
    const ok = dialog?.querySelector<HTMLButtonElement>('[data-wiki-tree-bulk-ok]') ?? null;
    const error = dialog?.querySelector<HTMLElement>('[data-wiki-tree-bulk-error]') ?? null;
    const slot = dialog?.querySelector<HTMLElement>('[data-wiki-tree-bulk-slot]') ?? null;
    const fail = (message: string): void => {
        if (error && dialog?.open) {
            error.textContent = message;
            error.hidden = false;
        } else {
            say(message);
        }
    };
    dialog?.addEventListener('close', () => {
        confirmed = null;
        slot?.replaceChildren();
        if (opener?.isConnected && !opener.closest('[hidden]')) {
            opener.focus();
        }
    });
    ok?.addEventListener('click', () => {
        if (!confirmed || ok.disabled) {
            return;
        }
        ok.disabled = true;
        void confirmed().finally(() => {
            ok.disabled = false;
        });
    });

    const ask = (action: BulkAction, message: string, run: () => Promise<void>, field: HTMLElement | null = null): void => {
        const box = dialog as HTMLDialogElement;
        (box.querySelector('[data-wiki-tree-bulk-message]') as HTMLElement).textContent = message;
        (ok as HTMLButtonElement).textContent = `${(ok as HTMLButtonElement).dataset[action]}`;
        (error as HTMLElement).hidden = true;
        (slot as HTMLElement).replaceChildren(...(field ? [field] : []));
        confirmed = run;
        if (typeof box.showModal === 'function') {
            box.showModal();
        } else {
            box.setAttribute('open', '');
        }
        (field?.querySelector<HTMLElement>('select') ?? ok as HTMLButtonElement).focus();
    };

    const post = async (action: string, body: Record<string, unknown>): Promise<{ status: number; data: BulkAnswer }> =>
        (await postTree(url(action), token, { pages: ids(), ...body }, fetcher)) as { status: number; data: BulkAnswer };

    const write = async (action: Exclude<BulkAction, 'export'>, body: Record<string, unknown> = {}): Promise<void> => {
        const leave = action !== 'move' && currentSelected();
        const { status: code, data } = await post(action, body);
        if (code !== 200) {
            refused(data, fail);

            return;
        }
        dialog?.close();
        after(data, leave);
    };

    const exportZip = async (): Promise<void> => {
        const response = await fetcher(url('export'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/zip, application/json' },
            body: JSON.stringify({ pages: ids(), _token: token }),
        });
        if (response.status !== 200) {
            let data: BulkAnswer = {};
            try {
                data = (await response.json()) as BulkAnswer;
            } catch {
                data = {};
            }
            refused(data, say);

            return;
        }
        const blob = await response.blob();
        const href = URL.createObjectURL(blob);
        const link = doc.createElement('a');
        link.href = href;
        link.download = fileName(response.headers.get('Content-Disposition'), 'export.zip');
        link.hidden = true;
        doc.body.append(link);
        link.click();
        link.remove();
        view.setTimeout(() => URL.revokeObjectURL(href), 1000);
        say(text('exported', Number(response.headers.get('X-Wiki-Exported-Pages') ?? ids().length)));
    };

    const parentField = (data: BulkAnswer): HTMLElement => {
        const box = doc.createElement('div');
        box.className = 'nowo-wiki-tree-bulk__field';
        const label = doc.createElement('label');
        const select = doc.createElement('select');
        select.id = 'nowo-wiki-tree-bulk-parent';
        select.className = `${bar.dataset.selectClass ?? ''}`;
        select.dataset.testid = 'wiki-tree-bulk-parent';
        label.htmlFor = select.id;
        label.textContent = `${bar.dataset.parentLabel}`;
        const options = (data.parents ?? []).map((parent) => new Option(`${' '.repeat(parent.depth ?? 0)}${parent.label}`, parent.id));
        if (data.root) {
            options.unshift(new Option(`${bar.dataset.root}`, ''));
        }
        select.replaceChildren(...options);
        box.append(label, select);

        return box;
    };

    const run = async (action: BulkAction | 'clear', button: HTMLElement): Promise<void> => {
        if (action === 'clear') {
            clear();
            (tree.querySelector<HTMLElement>(`${ITEM}[tabindex="0"]`) ?? tree.querySelector<HTMLElement>(ITEM))?.focus();

            return;
        }
        const n = ids().length;
        if (n === 0) {
            return;
        }
        if (n > max) {
            say(text('tooMany', n));

            return;
        }
        opener = button;
        switch (action) {
            case 'export':
                await exportZip();
                break;
            case 'archive':
                ask('archive', text('archiveConfirm', n), () => write('archive'));
                break;
            case 'delete': {
                const { status: code, data } = await post('delete', { preview: true });
                if (code !== 200) {
                    refused(data, say);

                    return;
                }
                ask('delete', `${data.message}`, () => write('delete'));
                break;
            }
            default: {
                const { status: code, data } = await post('parents', {});
                if (code !== 200) {
                    refused(data, say);

                    return;
                }
                const field = parentField(data);
                ask('move', text('moveContext', n), () => {
                    const value = (field.querySelector('select') as HTMLSelectElement).value;

                    return write('move', { parent: value === '' ? null : value });
                }, field);
            }
        }
    };

    bar.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest<HTMLButtonElement>('[data-wiki-tree-bulk-action]') : null;
        if (!button || button.disabled) {
            return;
        }
        button.disabled = true;
        run(button.dataset.wikiTreeBulkAction as BulkAction | 'clear', button)
            .catch(() => say(`${bar.dataset.failed}`))
            .finally(() => {
                button.disabled = false;
            });
    });

    render();
}
