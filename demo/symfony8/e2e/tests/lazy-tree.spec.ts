import AxeBuilder from '@axe-core/playwright';
import { test, expect, type Page } from '@playwright/test';

/**
 * 2.19 — the lazy page tree (tree.lazy in the demo): the sidebar renders the open part only and UiKit (>= 2.89) loads
 * the other branches from tree/children. Keyboard unfold, the one 404 of every refusal, the Retry row after a failed
 * load, the "more" row, moves of loaded rows (Alt+arrows) and the path without JavaScript.
 */
const home = '/tools/wiki/spaces/engineering';
const tree = (page: Page) => page.locator('[data-wiki-sidebar] [role="tree"][data-wiki-tree]');
const item = (page: Page, name: string) => tree(page).getByRole('treeitem', { name, exact: true });

test.describe.configure({ mode: 'serial' });

/** The labels of Architecture's loaded children, in their order. */
async function children(page: Page): Promise<string[]> {
  const owns = await item(page, 'Architecture').getAttribute('aria-owns');

  return tree(page).locator(`#${owns} > li > .nowo-ui-tree__row > [role="treeitem"] [data-nowo-ui-tree-label]`).allInnerTexts();
}

test.describe('Lazy page tree', () => {
  test('a closed branch is loaded on its first expand, from the keyboard', async ({ page }) => {
    await page.goto(home);
    await expect(tree(page)).toHaveAttribute('data-nowo-ui-tree-ready', '');
    await expect(page.locator('[data-wiki-tree-lazy]')).toHaveCount(1);
    await expect(item(page, 'Architecture')).toHaveAttribute('aria-expanded', 'false');
    await expect(item(page, 'Frontend')).toHaveCount(0);

    const loaded = page.waitForResponse((r) => r.url().includes('/tree/children?parent=') && r.status() === 200);
    await item(page, 'Architecture').focus();
    await page.keyboard.press('ArrowRight');
    const response = await loaded;
    expect(response.headers()['cache-control']).toContain('no-store');
    await expect(item(page, 'Architecture')).toHaveAttribute('aria-expanded', 'true');
    await expect(item(page, 'Frontend')).toBeVisible();
    await expect(item(page, 'Backend')).toBeVisible();
    // Frontend has a readable child: it is a lazy parent in its turn.
    await expect(item(page, 'Frontend')).toHaveAttribute('aria-expanded', 'false');
    // Arrow keys move along the loaded rows, in their saved order (other specs may have reordered them).
    const [first, second] = await children(page);
    await page.keyboard.press('ArrowDown');
    await expect(item(page, first)).toBeFocused();
    if (first !== 'Frontend') {
      await page.keyboard.press('ArrowDown');
      await expect(item(page, second)).toBeFocused();
    }
    await page.keyboard.press('ArrowRight');
    await expect(item(page, 'Tiptap Editor')).toBeVisible();

    const { violations } = await new AxeBuilder({ page }).include('[data-wiki-sidebar]').withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
    expect(violations.filter((v) => v.impact === 'serious' || v.impact === 'critical').map((v) => v.id)).toEqual([]);
    await expect(tree(page).locator('[style], [onclick]')).toHaveCount(0);
  });

  test('every refusal of tree/children is the same 404', async ({ page }) => {
    await page.goto(home);
    const url = (parent: string, space = 'engineering') => `/tools/wiki/spaces/${space}/tree/children?parent=${parent}`;
    const bodies: string[] = [];
    for (const [space, parent] of [['engineering', '00000000-0000-4000-8000-000000000000'], ['engineering', 'not-a-uuid'], ['no-such-space', '00000000-0000-4000-8000-000000000000']]) {
      const answer = await page.request.get(url(parent, space), { headers: { Accept: 'application/json' } });
      expect(answer.status()).toBe(404);
      bodies.push(await answer.text());
    }
    expect(new Set(bodies).size).toBe(1);
    expect(JSON.parse(bodies[0])).toEqual({ error: 'not_found' });
    expect((await page.request.get(url('00000000-0000-4000-8000-000000000000'), { headers: { Accept: 'text/html' } })).status()).toBe(406);
  });

  test('a failed load shows the Retry row, and Retry loads the branch', async ({ page }) => {
    let fail = true;
    await page.route(/\/tree\/children\?parent=/, async (route) => (fail ? route.fulfill({ status: 500, body: '' }) : route.continue()));
    await page.goto(home);
    await item(page, 'Architecture').focus();
    await page.keyboard.press('ArrowRight');
    const retry = tree(page).getByRole('treeitem', { name: /Retry/ });
    await expect(retry).toBeVisible();
    fail = false;
    await retry.press('Enter');
    await expect(item(page, 'Frontend')).toBeVisible();
  });

  test('a cut branch ends with the "more" row, a link to the parent page', async ({ page }) => {
    await page.route(/\/tree\/children\?parent=/, async (route) => {
      const answer = await route.fetch();
      const rows = (await answer.json()) as Array<Record<string, unknown>>;
      rows.push({ id: 'more:x', label: 'More pages…', href: '/tools/wiki/spaces/engineering/pages/architecture', draggable: false, drop: 'none', actions: false });
      await route.fulfill({ response: answer, json: rows });
    });
    await page.goto(home);
    await item(page, 'Architecture').focus();
    await page.keyboard.press('ArrowRight');
    const more = item(page, 'More pages…');
    await expect(more).toBeVisible();
    // UiKit writes the row link as a resolved URL.
    await expect(more).toHaveAttribute('href', /\/tools\/wiki\/spaces\/engineering\/pages\/architecture$/);
  });

  test('a loaded row moves with Alt+arrows, and the order is saved', async ({ page }) => {
    await page.goto(home);
    await item(page, 'Architecture').focus();
    await page.keyboard.press('ArrowRight');
    await expect(item(page, 'Frontend')).toBeVisible();
    const [first, second] = await children(page);
    await item(page, first).focus();
    await page.keyboard.press('Alt+ArrowDown');
    await expect(page.locator('[data-nowo-ui-tree-live]')).toHaveText(`“${first}” moved under “Architecture”, position 2 of 2.`);

    await page.reload();
    await item(page, 'Architecture').focus();
    await page.keyboard.press('ArrowRight');
    await expect(item(page, first)).toBeVisible();
    expect(await children(page)).toEqual([second, first]);
    await item(page, first).focus();
    await page.keyboard.press('Alt+ArrowUp');
    await expect(page.locator('[data-nowo-ui-tree-live]')).toHaveText(`“${first}” moved under “Architecture”, position 1 of 2.`);
  });

  test('the tree menu works on a loaded row', async ({ page }) => {
    await page.goto(home);
    await item(page, 'Architecture').focus();
    await page.keyboard.press('ArrowRight');
    await expect(item(page, 'Backend')).toBeVisible();
    // The «…» button of a JSON row, cloned from the lazy_actions template with the row's label.
    await expect(tree(page).locator('[data-wiki-lazy-menu][aria-label="Actions for “Backend”"]')).toHaveCount(1);
  });
});

test.describe('Lazy page tree without JavaScript', () => {
  test.use({ javaScriptEnabled: false });

  test('every page is reached through the pages’ own child lists', async ({ page }) => {
    await page.goto(home);
    // The server-rendered row is a plain link with the treeitem role (no recents or favourites link is relied on).
    await item(page, 'Architecture').click();
    await expect(page).toHaveURL(/\/pages\/architecture$/);
    await page.getByRole('main').getByRole('link', { name: 'Frontend', exact: true }).first().click();
    await expect(page).toHaveURL(/\/pages\/frontend$/);
    await page.getByRole('main').getByRole('link', { name: 'Tiptap Editor', exact: true }).first().click();
    await expect(page).toHaveURL(/\/pages\/tiptap-editor$/);
  });
});
