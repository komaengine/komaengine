import { expect, test } from '@playwright/test';
import { assertKeyboardReachable, assertPageQuality, observeRuntime } from '../helpers/quality.js';

// Plugins → Add new → Install → Enable against the directory index signed for
// this run and served as komaengine.com on the stack's own network (see
// tests/Release/browser-qa-smoke.sh). Each project runs on a fresh stack.

async function login(page) {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill('admin@koma.test');
    await page.locator('input[type="password"]').fill('password');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(/\/admin\/?$/);
}

test('a plugin is found in the directory, installed, and enabled', async ({ page }, testInfo) => {
    const runtimeFailures = observeRuntime(page);

    await login(page);

    await page.goto('/admin/plugins');
    await expect(page.getByRole('button', { name: 'Check for updates' })).toBeVisible();
    await assertPageQuality(page, testInfo, runtimeFailures, 'plugins-installed');

    await page.goto('/admin/plugins/add');
    await expect(page.getByTestId('directory-notice')).toContainText('It sends nothing about this site.');
    const card = page.getByTestId('directory-qa-reading-note');
    await expect(card.getByRole('heading', { name: 'QA Reading Note' })).toBeVisible();
    // Add new lists only what this site can run, so cards name no requirements.
    await expect(card).not.toContainText('Koma >=');
    await assertPageQuality(page, testInfo, runtimeFailures, 'plugins-add');
    // The keyboard check clicks the page's top-left corner, which is the admin
    // home link, so come back to Add new afterwards.
    await assertKeyboardReachable(page);
    await page.goto('/admin/plugins/add');

    await page.getByLabel('Search plugins').fill('chapter');
    await expect(card).toBeVisible();
    await page.getByLabel('Search plugins').fill('nothing like this');
    await expect(page.getByText('No plugin matches that search.')).toBeVisible();
    await page.getByLabel('Search plugins').fill('');
    await expect(card).toBeVisible();

    await card.getByRole('button', { name: 'Install' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Installed qa-reading-note 1.0.0. It stays off until you enable it.' })).toBeVisible();
    await assertPageQuality(page, testInfo, runtimeFailures, 'plugins-add-installed');

    await card.getByRole('button', { name: 'Enable' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Plugin enabled.' })).toBeVisible();
    await expect(card).toContainText('Installed and enabled');

    await page.goto('/admin/plugins');
    await expect(page.getByTestId('plugin-source-qa-reading-note')).toHaveText('From the directory');
    await expect(page.getByTestId('plugin-history')).toContainText('Install qa-reading-note 1.0.0');
    await assertPageQuality(page, testInfo, runtimeFailures, 'plugins-installed-after');

    await page.goto('/admin/plugins/upload');
    await expect(page.getByTestId('upload-warning')).toHaveText('Plugins run code with full access to your site. Install only plugins you trust.');
    await assertPageQuality(page, testInfo, runtimeFailures, 'plugins-upload');
    await assertKeyboardReachable(page);
});
