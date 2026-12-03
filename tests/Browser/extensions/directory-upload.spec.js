import { expect, test } from '@playwright/test';
import { assertPageQuality, observeRuntime } from '../helpers/quality.js';

// For tests/Release/extension-directory-smoke.sh: an administrator uploads a
// plugin no directory lists (KOMA_BROWSER_UPLOAD_ZIP) through the Upload
// form, and the Plugins list shows it beside the plugin the smoke installed
// from the directory with the commands.

async function login(page) {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOMA_BROWSER_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOMA_BROWSER_ADMIN_PASSWORD);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(/\/admin\/?$/);
}

test('an administrator uploads a plugin that no directory lists', async ({ page }, testInfo) => {
    const runtimeFailures = observeRuntime(page);

    await login(page);
    await page.goto('/admin/plugins/upload');
    await expect(page.getByTestId('upload-warning')).toHaveText('Plugins run code with full access to your site. Install only plugins you trust.');
    await page.getByLabel('Plugin ZIP file').setInputFiles(process.env.KOMA_BROWSER_UPLOAD_ZIP);
    await page.getByRole('button', { name: 'Install from file' }).click();

    const result = page.getByTestId('upload-result');
    await expect(result.getByRole('heading')).toHaveText('Installed QA Upload Note 1.0.0');
    await expect(result).toContainText('Uploaded — not verified: KomaEngine could not match this file to a signed directory package.');
    await assertPageQuality(page, testInfo, runtimeFailures, 'directory-upload');

    await page.goto('/admin/plugins');
    await expect(page.getByTestId('plugin-source-qa-upload-note')).toHaveText('Uploaded — not verified');
    await expect(page.getByTestId('plugin-source-qa-reading-note')).toHaveText('From the directory');
    await assertPageQuality(page, testInfo, runtimeFailures, 'directory-installed');
});
