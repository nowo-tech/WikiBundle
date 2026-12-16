/**
 * 2.12.0 (`preview.enabled`): the hover preview of the page body — Stimulus controller `nowo-wiki-preview` on the body
 * (`.nowo-wiki-content`, page_view.html.twig).
 *
 * - Triggers: the page links (`[data-wiki-preview-page]`, the page id) and the mentions (`[data-wiki-preview-person]`,
 *   the handle) the server marked (nowo_wiki_preview_marks). Delegated listeners, so links drawn later work too.
 * - Opens {@link PREVIEW_DELAY_MS} after the pointer enters a trigger or the keyboard focus reaches it; leaving before
 *   that cancels it. The card is a hint: `role="tooltip"`, the trigger's `aria-describedby` names it while it shows,
 *   the focus never moves into it. It stays while the pointer is over it (it can be read and selected) and closes
 *   on Escape, when the pointer leaves both, or when the focus leaves the trigger.
 * - A top-layer `popover="manual"` where the browser has the Popover API, else a fixed `hidden` box (same placing).
 * - The JSON comes from the value URL templates (`__ID__` / `__HANDLE__`); any answer but 200 shows nothing (the
 *   server answers a page the person may not read exactly like a missing one). Text only (textContent), the avatar
 *   and profile URLs only http(s) or same-site paths (the server checked them too). One request per trigger target
 *   and controller (kept), aborted when the card closes first.
 */
import { Controller } from '@hotwired/stimulus';

/** Delay before the card opens (ms). */
export const PREVIEW_DELAY_MS = 300;
/** Delay before the card closes once the pointer left the trigger and the card (ms). */
export const PREVIEW_HIDE_MS = 200;

export const PAGE_TRIGGER = '[data-wiki-preview-page]';
export const PERSON_TRIGGER = '[data-wiki-preview-person]';
const TRIGGER = `${PAGE_TRIGGER}, ${PERSON_TRIGGER}`;

/** A page preview from the page_preview route. */
export interface PagePreview {
    id: string;
    title: string;
    space: string;
    excerpt: string;
    updated_at: string;
}

/** A person card from the person_preview route. */
export interface PersonPreview {
    name: string;
    subtitle: string | null;
    avatar_url: string | null;
    url: string | null;
}

type Preview = { kind: 'page'; data: PagePreview } | { kind: 'person'; data: PersonPreview };

let sequence = 0;

/** Whether the browser has the Popover API (`popover` attribute, showPopover()). */
export const supportsPopover = (): boolean => Object.hasOwn(HTMLElement.prototype, 'popover');

/** An http(s) URL or a same-site path ("/…", never "//…"); anything else is dropped. */
export const safeUrl = (url: string | null | undefined): string | null =>
    typeof url === 'string' && (/^https?:\/\/[^\s\\]+$/i.test(url) || /^\/(?![/\\])\S*$/.test(url)) ? url : null;

export default class WikiPreviewController extends Controller<HTMLElement> {
    static values = { pageUrl: String, personUrl: String, updated: String };

    declare readonly pageUrlValue: string;
    declare readonly personUrlValue: string;
    declare readonly updatedValue: string;

    private card!: HTMLElement;
    private popover = false;
    private trigger: HTMLElement | null = null;
    private shownFor: HTMLElement | null = null;
    private openTimer: number | undefined;
    private hideTimer: number | undefined;
    private abort: AbortController | null = null;
    private cache = new Map<string, Promise<Preview | null>>();
    private listeners: AbortController | null = null;

    connect(): void {
        const doc = this.element.ownerDocument;
        this.card = doc.createElement('div');
        this.card.id = `nowo-wiki-preview-${++sequence}`;
        this.card.className = 'nowo-wiki-preview';
        this.card.setAttribute('role', 'tooltip');
        this.card.dataset.testid = 'wiki-preview-card';
        this.popover = supportsPopover();
        if (this.popover) {
            this.card.setAttribute('popover', 'manual');
        } else {
            this.card.hidden = true;
        }
        doc.body.append(this.card);

        this.listeners = new AbortController();
        const signal = this.listeners.signal;
        this.element.addEventListener('pointerover', (event) => this.enter(event.target), { signal });
        this.element.addEventListener('pointerout', (event) => this.leave(event.target, event.relatedTarget), { signal });
        this.element.addEventListener('focusin', (event) => this.enter(event.target), { signal });
        this.element.addEventListener('focusout', (event) => {
            if (this.triggerOf(event.target) !== null) {
                this.close();
            }
        }, { signal });
        this.card.addEventListener('pointerenter', () => this.view().clearTimeout(this.hideTimer), { signal });
        this.card.addEventListener('pointerleave', () => this.scheduleClose(), { signal });
        doc.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && this.shownFor !== null) {
                event.preventDefault();
                const back = this.shownFor;
                const fromCard = this.card.contains(doc.activeElement);
                this.close();
                // The focus goes back to the trigger only from inside the card, and that focus does not open it again
                // (the trigger is kept as the current one); a card opened by the pointer leaves the focus where it was.
                if (fromCard) {
                    this.trigger = back;
                    back.focus({ preventScroll: true });
                }
            }
        }, { signal });
    }

    disconnect(): void {
        this.close();
        this.listeners?.abort();
        this.listeners = null;
        this.card.remove();
    }

    private view(): Window {
        return this.element.ownerDocument.defaultView as Window;
    }

    private triggerOf(target: EventTarget | null): HTMLElement | null {
        return target instanceof Element ? target.closest<HTMLElement>(TRIGGER) : null;
    }

    private enter(target: EventTarget | null): void {
        const trigger = this.triggerOf(target);
        if (trigger === null || !this.element.contains(trigger)) {
            return;
        }
        this.view().clearTimeout(this.hideTimer);
        if (trigger === this.trigger) {
            return;
        }
        this.view().clearTimeout(this.openTimer);
        this.trigger = trigger;
        this.openTimer = this.view().setTimeout(() => void this.open(trigger), PREVIEW_DELAY_MS);
    }

    private leave(target: EventTarget | null, related: EventTarget | null): void {
        const trigger = this.triggerOf(target);
        if (trigger === null || (related instanceof Node && (trigger.contains(related) || this.card.contains(related)))) {
            return;
        }
        this.scheduleClose();
    }

    private scheduleClose(): void {
        const view = this.view();
        view.clearTimeout(this.openTimer);
        view.clearTimeout(this.hideTimer);
        this.hideTimer = view.setTimeout(() => this.close(), PREVIEW_HIDE_MS);
    }

    /** The request of a trigger: its cache key and URL (null: an empty mark). */
    private requestOf(trigger: HTMLElement): { key: string; url: string; kind: Preview['kind'] } | null {
        const id = trigger.dataset.wikiPreviewPage;
        if (id !== undefined) {
            return id === '' ? null : { key: `page:${id}`, url: this.pageUrlValue.replace('__ID__', encodeURIComponent(id)), kind: 'page' };
        }
        const handle = `${trigger.dataset.wikiPreviewPerson}`;

        return handle === '' ? null : { key: `person:${handle}`, url: this.personUrlValue.replace('__HANDLE__', encodeURIComponent(handle)), kind: 'person' };
    }

    private async open(trigger: HTMLElement): Promise<void> {
        const request = this.requestOf(trigger);
        if (request === null) {
            return;
        }
        let pending = this.cache.get(request.key);
        if (pending === undefined) {
            this.abort = new AbortController();
            pending = this.fetchPreview(request.url, request.kind, this.abort.signal);
            this.cache.set(request.key, pending);
            // A refused or failed request is asked again next time (the limit may have passed).
            void pending.then((preview) => {
                if (preview === null) {
                    this.cache.delete(request.key);
                }
            });
        }
        const preview = await pending;
        if (this.trigger !== trigger || preview === null) {
            return;
        }
        this.show(trigger, preview);
    }

    private async fetchPreview(url: string, kind: Preview['kind'], signal: AbortSignal): Promise<Preview | null> {
        try {
            const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal });
            if (response.status !== 200) {
                return null;
            }
            const data = (await response.json()) as PagePreview | PersonPreview;

            return kind === 'page' ? { kind, data: data as PagePreview } : { kind, data: data as PersonPreview };
        } catch {
            return null;
        }
    }

    private show(trigger: HTMLElement, preview: Preview): void {
        this.hideCard();
        this.render(preview);
        const ids = (trigger.getAttribute('aria-describedby') ?? '').split(/\s+/).filter((id) => id !== '');
        trigger.setAttribute('aria-describedby', [...ids, this.card.id].join(' '));
        this.shownFor = trigger;
        if (this.popover) {
            this.card.showPopover();
        } else {
            this.card.hidden = false;
        }
        this.place(trigger);
    }

    /** Below the trigger (above it without room), kept inside the viewport. */
    private place(trigger: HTMLElement): void {
        const view = this.view();
        const box = trigger.getBoundingClientRect();
        const width = this.card.offsetWidth;
        const height = this.card.offsetHeight;
        const below = box.bottom + 8;
        const top = below + height > view.innerHeight && box.top - height - 8 >= 0 ? box.top - height - 8 : below;
        this.card.style.top = `${Math.max(0, top)}px`;
        this.card.style.left = `${Math.max(8, Math.min(box.left, view.innerWidth - width - 8))}px`;
    }

    private render(preview: Preview): void {
        const doc = this.element.ownerDocument;
        const line = (className: string, text: string, tag = 'p'): HTMLElement => {
            const el = doc.createElement(tag);
            el.className = className;
            el.textContent = text;

            return el;
        };
        if (preview.kind === 'page') {
            const { title, space, excerpt, updated_at: updatedAt } = preview.data;
            const parts: HTMLElement[] = [line('nowo-wiki-preview__space', space), line('nowo-wiki-preview__title', title, 'strong')];
            if (excerpt !== '') {
                parts.push(line('nowo-wiki-preview__excerpt', excerpt));
            }
            const date = new Date(updatedAt);
            if (!Number.isNaN(date.getTime())) {
                const formatted = new Intl.DateTimeFormat(doc.documentElement.lang || undefined, { dateStyle: 'medium' }).format(date);
                parts.push(line('nowo-wiki-preview__meta', this.updatedValue.replace('%date%', formatted)));
            }
            this.card.replaceChildren(...parts);

            return;
        }
        const { name, subtitle, avatar_url: avatar, url } = preview.data;
        const parts: HTMLElement[] = [];
        const src = safeUrl(avatar);
        if (src !== null) {
            const img = doc.createElement('img');
            img.className = 'nowo-wiki-preview__avatar';
            img.alt = '';
            img.src = src;
            img.referrerPolicy = 'no-referrer';
            img.loading = 'lazy';
            img.width = 40;
            img.height = 40;
            parts.push(img);
        }
        const title = doc.createElement('strong');
        title.className = 'nowo-wiki-preview__title';
        const href = safeUrl(url);
        if (href !== null) {
            const link = line('nowo-wiki-preview__link', name, 'a') as HTMLAnchorElement;
            link.href = href;
            title.append(link);
        } else {
            title.textContent = name;
        }
        parts.push(title);
        if (subtitle !== null && subtitle !== '') {
            parts.push(line('nowo-wiki-preview__meta', subtitle));
        }
        this.card.replaceChildren(...parts);
    }

    private hideCard(): void {
        const trigger = this.shownFor;
        if (trigger !== null) {
            const ids = (trigger.getAttribute('aria-describedby') ?? '').split(/\s+/).filter((id) => id !== '' && id !== this.card.id);
            if (ids.length === 0) {
                trigger.removeAttribute('aria-describedby');
            } else {
                trigger.setAttribute('aria-describedby', ids.join(' '));
            }
        }
        this.shownFor = null;
        if (this.popover) {
            if (this.card.matches(':popover-open')) {
                this.card.hidePopover();
            }
        } else {
            this.card.hidden = true;
        }
    }

    private close(): void {
        const view = this.view();
        view.clearTimeout(this.openTimer);
        view.clearTimeout(this.hideTimer);
        this.trigger = null;
        this.abort?.abort();
        this.abort = null;
        this.hideCard();
    }
}
