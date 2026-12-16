import { test, expect, type Page } from '@playwright/test';

/**
 * 2.12 — hover preview of page links and mentions (preview.enabled) and multi-select in the page tree
 * (tree.multi_select). Read-only here: the selection is exported, never moved or deleted (other specs use the tree).
 */
const space = '/tools/wiki/spaces/engineering';
const showcase = `${space}/pages/milkdown-showcase`;
const tree = (page: Page) => page.locator('[data-wiki-sidebar] [role="tree"][data-wiki-tree]');
const item = (page: Page, name: string) => tree(page).getByRole('treeitem', { name, exact: true });
const bar = (page: Page) => page.getByTestId('wiki-tree-bulk');
const card = (page: Page) => page.getByTestId('wiki-preview-card');

test.describe('Hover preview (2.12)', () => {
  test('a page link shows its card on hover and on focus; Escape closes it', async ({ page }) => {
    await page.goto(showcase);
    const link = page.locator('.nowo-wiki-content a[data-wiki-preview-page]').first();
    await expect(link).toBeVisible();
    await link.hover();
    await expect(card(page)).toBeVisible();
    await expect(card(page)).toHaveAttribute('role', 'tooltip');
    await expect(card(page).locator('.nowo-wiki-preview__space')).toHaveText('Engineering');
    const id = await card(page).getAttribute('id');
    await expect(link).toHaveAttribute('aria-describedby', id!);
    await page.keyboard.press('Escape');
    await expect(card(page)).toBeHidden();
    await expect(link).not.toHaveAttribute('aria-describedby', /.+/);

    await page.mouse.move(0, 0);
    await link.focus();
    await expect(card(page)).toBeVisible();
    await expect(link).toBeFocused();
  });

  test('a mention shows the host person card', async ({ page }) => {
    await page.goto(showcase);
    const mention = page.locator('.nowo-wiki-content [data-wiki-preview-person="demo"]').first();
    await mention.hover();
    await expect(card(page)).toContainText('Demo User');
    await expect(card(page)).toContainText('Wiki maintainer');
  });

  test('a page the reader may not see answers like a missing one', async ({ page }) => {
    await page.goto(showcase);
    const answer = await page.evaluate(async (url) => {
      const r = await fetch(url, { headers: { Accept: 'application/json' } });
      return { status: r.status, body: await r.text(), cache: r.headers.get('cache-control') };
    }, `${space}/preview/00000000-0000-4000-8000-000000000000`);
    expect(answer).toEqual({ status: 404, body: '{"error":"not_found"}', cache: expect.stringContaining('no-store') });
  });
});

test.describe('Tree multi-select (2.12)', () => {
  test('Ctrl + click, Shift + click, Space and Escape select rows; the bulk bar follows', async ({ page }) => {
    await page.goto(`${space}/pages/resources`);
    await expect(tree(page)).toHaveAttribute('aria-multiselectable', 'true');
    await expect(bar(page)).toBeHidden();
    await item(page, 'Resources').click({ modifiers: ['ControlOrMeta'] });
    await expect(page).toHaveURL(new RegExp(`${space}/pages/resources$`));
    await expect(item(page, 'Resources')).toHaveAttribute('aria-selected', 'true');
    await expect(bar(page)).toBeVisible();
    await expect(page.getByTestId('wiki-tree-bulk-count')).toHaveText('Selected: 1');
    await item(page, 'Retired runbooks').click({ modifiers: ['ControlOrMeta'] });
    await expect(page.getByTestId('wiki-tree-bulk-count')).toHaveText('Selected: 2');
    await page.keyboard.press('Escape');
    await expect(bar(page)).toBeHidden();
    await expect(item(page, 'Resources')).toHaveAttribute('aria-selected', 'false');

    await item(page, 'Resources').focus();
    await page.keyboard.press('Space');
    await expect(item(page, 'Resources')).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByTestId('wiki-tree-menu-status')).toHaveText('Selected: 1');
    await page.keyboard.press('Space');
    await expect(bar(page)).toBeHidden();
  });

  test('Export downloads the selection as a ZIP', async ({ page }) => {
    await page.goto(`${space}/pages/resources`);
    await item(page, 'Resources').click({ modifiers: ['ControlOrMeta'] });
    const download = page.waitForEvent('download');
    await page.getByTestId('wiki-tree-bulk-export').click();
    expect((await download).suggestedFilename()).toMatch(/^engineering-selection-.*\.zip$/);
  });
});
