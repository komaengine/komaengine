import { expect, test } from '@playwright/test';
import { assertKeyboardReachable, assertPageQuality, observeRuntime } from '../helpers/quality.js';

// Themes → Add new → Install → Activate against the directory index signed for
// this run (see tests/Release/browser-qa-smoke.sh). The preview image is
// fetched and checked by the server and served from the admin.

async function login(page) {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill('admin@koma.test');
    await page.locator('input[type="password"]').fill('password');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(/\/admin\/?$/);
}

test('a theme is found in the directory with its preview, installed, and activated', async ({ page }, testInfo) => {
    const runtimeFailures = observeRuntime(page);
    const offsite = [];
    page.on('request', (request) => {
        if (new URL(request.url()).hostname === 'komaengine.com') {
            offsite.push(request.url());
        }
    });

    await login(page);

    await page.goto('/admin/themes');
    await expect(page.getByRole('button', { name: 'Check for updates' })).toBeVisible();
    await assertPageQuality(page, testInfo, runtimeFailures, 'themes-installed');

    await page.goto('/admin/themes/add');
    await expect(page.getByTestId('directory-notice')).toContainText('preview images are fetched and checked by your server');
    const card = page.getByTestId('directory-qa-paper');
    await expect(card.getByRole('heading', { name: 'QA Paper' })).toBeVisible();
    const preview = card.getByRole('img', { name: 'QA Paper theme preview' });
    await expect(preview).toHaveAttribute('src', /^\/admin\/themes\/directory-previews\/[0-9a-f]{64}$/);
    await expect.poll(() => preview.evaluate((image) => image.complete && image.naturalWidth)).toBe(640);
    await assertPageQuality(page, testInfo, runtimeFailures, 'themes-add');
    // The keyboard check clicks the page's top-left corner, which is the admin
    // home link, so come back to Add new afterwards.
    await assertKeyboardReachable(page);
    await page.goto('/admin/themes/add');

    await card.getByRole('button', { name: 'Install' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Installed qa-paper 1.0.0.' })).toBeVisible();
    await card.getByRole('button', { name: 'Activate' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Theme activated.' })).toBeVisible();
    await expect(card).toContainText('Installed and active');
    await assertPageQuality(page, testInfo, runtimeFailures, 'themes-add-activated');

    await page.goto('/admin/themes');
    await expect(page.getByTestId('theme-source-qa-paper')).toHaveText('From the directory');
    await expect(page.getByTestId('theme-history')).toContainText('Install qa-paper 1.0.0');
    await assertPageQuality(page, testInfo, runtimeFailures, 'themes-installed-after');

    await page.goto('/admin/themes/upload');
    await expect(page.getByTestId('upload-warning')).toHaveText('Themes run code with full access to your site. Install only themes you trust.');
    await assertPageQuality(page, testInfo, runtimeFailures, 'themes-upload');

    expect(offsite, 'the browser loaded something from komaengine.com').toEqual([]);
});
