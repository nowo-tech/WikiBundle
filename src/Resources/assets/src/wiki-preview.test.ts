import { Application } from '@hotwired/stimulus';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import WikiPreviewController, { PREVIEW_DELAY_MS, PREVIEW_HIDE_MS, safeUrl, supportsPopover } from './wiki-preview';

const PAGE = { id: 'p1', title: 'Roadmap', space: 'Product', excerpt: 'The plan for the year.', updated_at: '2026-12-01T10:00:00+00:00' };
const PERSON = { name: 'Ada Lovelace', subtitle: 'Engineering', avatar_url: 'https://cdn.example/ada.png', url: '/people/ada' };

let app: Application;
let fetchMock: ReturnType<typeof vi.fn>;
let popover = false;

const json = (status: number, data: unknown): Response => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } });

async function mount(body = ''): Promise<HTMLElement> {
    document.body.innerHTML = '<div data-controller="nowo-wiki-preview" data-nowo-wiki-preview-page-url-value="/preview/__ID__"'
        + ' data-nowo-wiki-preview-person-url-value="/preview/people/__HANDLE__" data-nowo-wiki-preview-updated-value="Updated %date%">'
        + (body || '<p><a href="/p/1" data-wiki-preview-page="p1" id="l1">Roadmap</a> <a href="/p/2" data-wiki-preview-page="p2" id="l2" aria-describedby="other">Two</a>'
            + ' <span class="nowo-md-mention" data-wiki-preview-person="ada" id="m1" tabindex="0">@ada</span> <a href="/x" id="plain">x</a>'
            + ' <a data-wiki-preview-page="" id="empty">e</a> <a data-wiki-preview-person="" id="emptyp">e</a></p>')
        + '</div><button id="out">out</button>';
    app = Application.start(document.documentElement);
    app.register('nowo-wiki-preview', WikiPreviewController);
    await Promise.resolve();
    await Promise.resolve();

    return document.querySelector('[data-controller]') as HTMLElement;
}

const card = (): HTMLElement => document.querySelector('.nowo-wiki-preview') as HTMLElement;
const el = (id: string): HTMLElement => document.getElementById(id) as HTMLElement;
const over = (target: Element, related: Element | null = null): void => {
    target.dispatchEvent(new MouseEvent('pointerover', { bubbles: true, relatedTarget: related }));
};
const out = (target: Element, related: Element | null = null): void => {
    target.dispatchEvent(new MouseEvent('pointerout', { bubbles: true, relatedTarget: related }));
};
const settle = async (): Promise<void> => {
    await vi.advanceTimersByTimeAsync(PREVIEW_DELAY_MS);
    for (let i = 0; i < 10; i += 1) {
        await Promise.resolve();
    }
};

beforeEach(() => {
    vi.useFakeTimers();
    fetchMock = vi.fn(async (url: string) => (url.includes('/people/') ? json(200, PERSON) : json(200, PAGE)));
    vi.stubGlobal('fetch', fetchMock);
    popover = false;
});

afterEach(async () => {
    // Removing the elements first disconnects the controllers (their document listeners go too); a stopped
    // application no longer sees the removal.
    document.body.innerHTML = '';
    for (let i = 0; i < 5; i += 1) {
        await Promise.resolve();
    }
    app?.stop();
    vi.unstubAllGlobals();
    vi.useRealTimers();
    vi.restoreAllMocks();
    if (popover) {
        delete (HTMLElement.prototype as unknown as Record<string, unknown>).popover;
        delete (HTMLElement.prototype as unknown as Record<string, unknown>).showPopover;
        delete (HTMLElement.prototype as unknown as Record<string, unknown>).hidePopover;
    }
});

/** A minimal Popover API on the prototype (jsdom has none). */
function withPopover(): void {
    popover = true;
    Object.defineProperty(HTMLElement.prototype, 'popover', { configurable: true, get() { return this.getAttribute('popover'); } });
    Object.defineProperty(HTMLElement.prototype, 'showPopover', { configurable: true, value(this: HTMLElement) { this.dataset.open = '1'; } });
    Object.defineProperty(HTMLElement.prototype, 'hidePopover', { configurable: true, value(this: HTMLElement) { delete this.dataset.open; } });
    const matches = Element.prototype.matches;
    vi.spyOn(Element.prototype, 'matches').mockImplementation(function (this: Element, selector: string) {
        return selector === ':popover-open' ? (this as HTMLElement).dataset.open === '1' : matches.call(this, selector);
    });
}

describe('helpers', () => {
    it('safeUrl keeps http(s) URLs and same-site paths only', () => {
        expect(safeUrl('https://a.example/x.png')).toBe('https://a.example/x.png');
        expect(safeUrl('/people/1')).toBe('/people/1');
        expect(safeUrl('//evil.example/x')).toBeNull();
        expect(safeUrl('/\\evil')).toBeNull();
        expect(safeUrl('javascript:alert(1)')).toBeNull();
        expect(safeUrl('https://a b')).toBeNull();
        expect(safeUrl(null)).toBeNull();
        expect(safeUrl(undefined)).toBeNull();
    });

    it('supportsPopover follows the prototype', () => {
        expect(supportsPopover()).toBe(false);
        withPopover();
        expect(supportsPopover()).toBe(true);
    });
});

describe('page preview', () => {
    it('opens after the delay on hover, as a tooltip described by the link', async () => {
        await mount();
        expect(card().getAttribute('role')).toBe('tooltip');
        expect(card().hidden).toBe(true);
        over(el('l1'));
        await vi.advanceTimersByTimeAsync(PREVIEW_DELAY_MS - 1);
        expect(fetchMock).not.toHaveBeenCalled();
        await settle();
        expect(fetchMock).toHaveBeenCalledWith('/preview/p1', expect.objectContaining({ credentials: 'same-origin', headers: { Accept: 'application/json' } }));
        expect(card().hidden).toBe(false);
        expect(card().querySelector('.nowo-wiki-preview__title')?.textContent).toBe('Roadmap');
        expect(card().querySelector('.nowo-wiki-preview__space')?.textContent).toBe('Product');
        expect(card().querySelector('.nowo-wiki-preview__excerpt')?.textContent).toBe('The plan for the year.');
        expect(card().querySelector('.nowo-wiki-preview__meta')?.textContent).toMatch(/^Updated /);
        expect(el('l1').getAttribute('aria-describedby')).toBe(card().id);
        expect(card().style.top).not.toBe('');
    });

    it('keeps the text as text (no HTML), without an excerpt or a valid date', async () => {
        fetchMock.mockResolvedValue(json(200, { ...PAGE, title: '<img src=x onerror=alert(1)>', excerpt: '', updated_at: 'nope' }));
        await mount();
        over(el('l1'));
        await settle();
        expect(card().querySelector('img')).toBeNull();
        expect(card().querySelector('.nowo-wiki-preview__title')?.textContent).toBe('<img src=x onerror=alert(1)>');
        expect(card().querySelector('.nowo-wiki-preview__excerpt')).toBeNull();
        expect(card().querySelector('.nowo-wiki-preview__meta')).toBeNull();
    });

    it('opens on keyboard focus and closes when the focus leaves; keeps other describedby ids', async () => {
        await mount();
        el('l2').focus();
        await settle();
        expect(el('l2').getAttribute('aria-describedby')).toBe(`other ${card().id}`);
        el('out').focus();
        expect(el('l2').getAttribute('aria-describedby')).toBe('other');
        expect(card().hidden).toBe(true);
    });

    it('a move away before the delay cancels it', async () => {
        await mount();
        over(el('l1'));
        out(el('l1'), el('out'));
        await settle();
        await vi.advanceTimersByTimeAsync(PREVIEW_HIDE_MS);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('stays while the pointer is on the card, closes after leaving both', async () => {
        await mount();
        over(el('l1'));
        await settle();
        out(el('l1'), card());
        card().dispatchEvent(new Event('pointerenter'));
        await vi.advanceTimersByTimeAsync(PREVIEW_HIDE_MS * 2);
        expect(card().hidden).toBe(false);
        card().dispatchEvent(new Event('pointerleave'));
        await vi.advanceTimersByTimeAsync(PREVIEW_HIDE_MS);
        expect(card().hidden).toBe(true);
        expect(el('l1').hasAttribute('aria-describedby')).toBe(false);
    });

    it('a move inside the trigger keeps it; hovering the same trigger again does not restart it', async () => {
        await mount('<a href="/p/1" data-wiki-preview-page="p1" id="l1"><b id="inner">Road</b>map</a>');
        over(el('l1'));
        out(el('l1'), el('inner'));
        over(el('inner'));
        await settle();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(card().hidden).toBe(false);
    });

    it('Escape closes it and leaves the focus where it was; other keys and no card do nothing', async () => {
        await mount();
        const escape = (): KeyboardEvent => {
            const event = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
            document.dispatchEvent(event);

            return event;
        };
        expect(escape().defaultPrevented).toBe(false);
        over(el('l1'));
        await settle();
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', bubbles: true }));
        expect(card().hidden).toBe(false);
        expect(escape().defaultPrevented).toBe(true);
        expect(card().hidden).toBe(true);
        expect(document.activeElement).not.toBe(el('l1'));

        // A focused trigger keeps the focus; focusing it again later opens the card.
        el('l1').focus();
        await settle();
        expect(card().hidden).toBe(false);
        expect(escape().defaultPrevented).toBe(true);
        expect(card().hidden).toBe(true);
        expect(document.activeElement).toBe(el('l1'));
    });

    it('Escape from inside the card gives the focus back to the trigger without opening the card again', async () => {
        await mount();
        over(el('l1'));
        await settle();
        const inside = document.createElement('button');
        card().append(inside);
        inside.focus();
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
        expect(document.activeElement).toBe(el('l1'));
        await settle();
        expect(card().hidden).toBe(true);
    });

    it('ignores events from text nodes and a describedby the page removed meanwhile', async () => {
        await mount();
        const text = el('l1').firstChild as Text;
        text.dispatchEvent(new MouseEvent('pointerover', { bubbles: true }));
        await settle();
        expect(fetchMock).not.toHaveBeenCalled();

        over(el('l1'));
        await settle();
        expect(card().hidden).toBe(false);
        el('l1').removeAttribute('aria-describedby');
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
        expect(card().hidden).toBe(true);
        expect(el('l1').hasAttribute('aria-describedby')).toBe(false);
    });

    it('asks once per page (kept), asks again after a refusal, and shows nothing for a refusal', async () => {
        fetchMock.mockResolvedValueOnce(json(404, { error: 'not_found' }));
        await mount();
        over(el('l1'));
        await settle();
        expect(card().hidden).toBe(true);
        out(el('l1'), el('out'));
        await vi.advanceTimersByTimeAsync(PREVIEW_HIDE_MS);
        over(el('l1'));
        await settle();
        expect(card().hidden).toBe(false);
        out(el('l1'), el('out'));
        await vi.advanceTimersByTimeAsync(PREVIEW_HIDE_MS);
        over(el('l1'));
        await settle();
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('a network failure shows nothing', async () => {
        fetchMock.mockRejectedValueOnce(new Error('offline'));
        await mount();
        over(el('l1'));
        await settle();
        expect(card().hidden).toBe(true);
    });

    it('an answer for a trigger left meanwhile is not shown', async () => {
        let resolve: (r: Response) => void = () => undefined;
        fetchMock.mockReturnValueOnce(new Promise<Response>((r) => { resolve = r; }));
        await mount();
        over(el('l1'));
        await vi.advanceTimersByTimeAsync(PREVIEW_DELAY_MS);
        over(el('l2'));
        resolve(json(200, PAGE));
        await settle();
        expect(el('l1').hasAttribute('aria-describedby')).toBe(false);
    });

    it('ignores plain links, empty marks and triggers outside the body', async () => {
        await mount();
        over(el('plain'));
        over(el('empty'));
        await settle();
        over(el('emptyp'));
        await settle();
        out(el('plain'));
        el('out').dispatchEvent(new MouseEvent('pointerover', { bubbles: true }));
        document.dispatchEvent(new FocusEvent('focusin'));
        el('plain').dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('places the card above the trigger without room below, inside the viewport', async () => {
        await mount();
        vi.spyOn(el('l1'), 'getBoundingClientRect').mockReturnValue({ top: 700, bottom: 720, left: 2000, right: 2040, width: 40, height: 20, x: 2000, y: 700, toJSON: () => ({}) });
        Object.defineProperty(card(), 'offsetHeight', { configurable: true, value: 100 });
        Object.defineProperty(card(), 'offsetWidth', { configurable: true, value: 300 });
        vi.spyOn(window, 'innerHeight', 'get').mockReturnValue(768);
        vi.spyOn(window, 'innerWidth', 'get').mockReturnValue(1024);
        over(el('l1'));
        await settle();
        expect(card().style.top).toBe('592px');
        expect(card().style.left).toBe('716px');
    });

    it('uses a manual popover where the browser has one', async () => {
        withPopover();
        await mount();
        expect(card().getAttribute('popover')).toBe('manual');
        over(el('l1'));
        await settle();
        expect(card().dataset.open).toBe('1');
        over(el('l2'));
        await settle();
        expect(el('l1').hasAttribute('aria-describedby')).toBe(false);
        expect(card().dataset.open).toBe('1');
        el('out').focus();
        el('l2').dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
        expect(card().dataset.open).toBeUndefined();
        el('l2').dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
    });

    it('removes the card when the controller goes away', async () => {
        const root = await mount();
        expect(card()).not.toBeNull();
        root.remove();
        await Promise.resolve();
        expect(card()).toBeNull();
    });
});

describe('person card', () => {
    it('shows the name (a link to the profile), the subtitle and the avatar', async () => {
        await mount();
        over(el('m1'));
        await settle();
        expect(fetchMock).toHaveBeenCalledWith('/preview/people/ada', expect.anything());
        const img = card().querySelector('img') as HTMLImageElement;
        expect(img.src).toBe('https://cdn.example/ada.png');
        expect(img.alt).toBe('');
        expect(img.referrerPolicy).toBe('no-referrer');
        const link = card().querySelector('a') as HTMLAnchorElement;
        expect(link.getAttribute('href')).toBe('/people/ada');
        expect(link.textContent).toBe('Ada Lovelace');
        expect(card().querySelector('.nowo-wiki-preview__meta')?.textContent).toBe('Engineering');
    });

    it('drops unsafe URLs and an empty subtitle', async () => {
        fetchMock.mockResolvedValue(json(200, { name: 'Ada', subtitle: '', avatar_url: 'javascript:x', url: '//evil' }));
        await mount();
        over(el('m1'));
        await settle();
        expect(card().querySelector('img')).toBeNull();
        expect(card().querySelector('a')).toBeNull();
        expect(card().querySelector('.nowo-wiki-preview__title')?.textContent).toBe('Ada');
        expect(card().querySelector('.nowo-wiki-preview__meta')).toBeNull();
    });

    it('a null subtitle', async () => {
        fetchMock.mockResolvedValue(json(200, { name: 'Ada', subtitle: null, avatar_url: null, url: null }));
        await mount();
        over(el('m1'));
        await settle();
        expect(card().querySelector('.nowo-wiki-preview__meta')).toBeNull();
    });
});
