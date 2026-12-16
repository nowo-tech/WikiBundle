import { test, expect } from '@playwright/test';

/**
 * WikiBundle 2.13 — Milkdown 1.20 `::embed` rendered on the server from the provider registry (the demo's youtube
 * provider): a sandboxed frame on the page view, a link on the published page, a refused directive as plain text.
 */
const embeds = '/tools/wiki/spaces/engineering/pages/embeds';
const frameUrl = 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ';

test.describe('Embeds', () => {
  test('the page view frames an accepted embed, sandboxed, from the provider template', async ({ page }) => {
    const response = await page.goto(embeds);
    // The demo CSP allows frames from the provider's origin only.
    expect(response?.headers()['content-security-policy']).toBe("frame-src 'self' https://www.youtube-nocookie.com");

    const content = page.getByTestId('wiki-content');
    const frame = content.locator('iframe.nowo-wiki-embed__frame');
    await expect(frame).toHaveCount(1);
    await expect(frame).toHaveAttribute('src', frameUrl);
    await expect(frame).toHaveAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
    await expect(frame).toHaveAttribute('referrerpolicy', 'no-referrer');
    await expect(frame).toHaveAttribute('loading', 'lazy');
    await expect(frame).toHaveAttribute('allow', 'fullscreen');
    await expect(frame).toHaveAttribute('title', 'YouTube video');
    await expect(content.locator('.nowo-wiki-embed--frame.nowo-wiki-embed--16-9 .nowo-wiki-embed__box')).toBeVisible();
    // The crafted directive (its own src) is refused: text, no second frame, no link to its URL.
    await expect(content.locator('.nowo-wiki-embed--invalid')).toHaveText('embed · provider: youtube');
    await expect(content.locator('iframe')).toHaveCount(1);
    await expect(content.locator('a[href*="example.com"]')).toHaveCount(0);
  });

  test('the published page shows the embed as a link, never a frame', async ({ page }) => {
    await page.goto(embeds);
    await page.getByTestId('demo-public-kb').click();
    await expect(page).toHaveURL(/\/kb\/[^/]+\/engineering$/);
    await page.getByRole('link', { name: 'Embeds' }).click();
    await expect(page).toHaveURL(/\/kb\/[^/]+\/engineering\/embeds$/);

    const body = page.locator('.nowo-wiki-published__body');
    await expect(body.locator('a.nowo-wiki-embed__link')).toHaveAttribute('href', frameUrl);
    await expect(body.locator('a.nowo-wiki-embed__link')).toHaveText('YouTube video');
    await expect(page.locator('iframe')).toHaveCount(0);
    await expect(body.locator('.nowo-wiki-embed--invalid')).toHaveText('embed · provider: youtube');
  });
});
