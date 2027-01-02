import { test, expect } from '@playwright/test';
import { headerAction } from './helpers';

/**
 * 2.19 — page templates (templates.enabled in the demo): a manager creates a template, "New page" starts from it, and
 * the host's "Write postmortem" flow creates a page from the template of purpose "postmortem".
 */
const space = '/tools/wiki/spaces/engineering';

test.describe.configure({ mode: 'serial' });

test.describe('Page templates', () => {
  test('a manager creates a template and a new page starts from it', async ({ page }) => {
    await page.goto(`${space}/templates?new=1`);
    const title = `Weekly sync ${Date.now()}`;
    await page.getByLabel('Title', { exact: true }).fill(title);
    await page.getByLabel('Body (Markdown)').fill('## Notes\n\nBy {{author}} on {{date}}. Keep `{{date}}` in code.');
    await page.getByRole('button', { name: 'Save template' }).click();
    await expect(page).toHaveURL(new RegExp(`${space}/templates$`));
    await expect(page.getByTestId('wiki-templates-page')).toContainText(title);
    await expect(page.getByTestId('wiki-templates-page')).toContainText('Postmortem: {{incident.title}}');

    await page.goto(`${space}/pages/new`);
    await page.getByLabel('Title', { exact: true }).fill(`Sync notes ${Date.now()}`);
    await page.getByTestId('wiki-new-page-template').selectOption({ label: title });
    await page.getByRole('button', { name: /Create|Save/ }).first().click();
    await expect(page.locator('main')).toContainText('Notes');
    await expect(page.locator('main')).not.toContainText('{{author}}');
    await expect(page.locator('main code')).toContainText('{{date}}');
  });

  test('"Save as template" copies a page into the space templates', async ({ page }) => {
    await page.goto(`${space}/pages/deploy`);
    await (await headerAction(page, page.getByTestId('wiki-save-as-template'))).click();
    const dialog = page.locator('dialog[open]');
    await expect(dialog).toContainText('Everyone who may use the templates of this space');
    await dialog.getByRole('button', { name: 'Save as template' }).click();
    await expect(page).toHaveURL(/\/templates\/[0-9a-f-]{36}\/edit$/);
    await expect(page.getByLabel('Title', { exact: true })).toHaveValue('Deploy');
  });

  test('"Write postmortem" creates a page from the host template', async ({ page }) => {
    await page.goto(`${space}/pages/welcome`);
    await page.getByTestId('demo-write-postmortem').getByRole('button').click();
    await expect(page).toHaveURL(/\/pages\/postmortem-checkout-errors/);
    await expect(page.locator('main')).toContainText('Checkout errors (INC-');
    await expect(page.locator('main')).toContainText('Root cause');
  });
});
