import { expect, test } from '@playwright/test';
import { assertPageQuality, observeRuntime } from '../helpers/quality.js';

// Updating from the Updates page on a flat-file install, against a release feed signed for this
// run and served as komaengine.com (tests/Release/core-update-browser-smoke.sh).
// KOMA_BROWSER_UPDATE_TO is the version on offer; KOMA_BROWSER_UPDATE_EXPECT
// is "done", or "rolled_back" for a release whose migration fails.

const to = process.env.KOMA_BROWSER_UPDATE_TO;
const expectation = process.env.KOMA_BROWSER_UPDATE_EXPECT || 'done';

async function login(page) {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOMA_BROWSER_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOMA_BROWSER_ADMIN_PASSWORD);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(/\/admin\/?$/);
}

test(`Updating to ${to} is followed on the page until it is ${expectation}`, async ({ page, browser }, testInfo) => {
    test.setTimeout(420_000);
    const runtimeFailures = observeRuntime(page);
    // The admin layout scrolls inside its own area, so a full-page capture
    // stops at the window; the page's own root shows it whole for review.
    const whole = page.locator('[wire\\:name="admin.updates"]');

    await login(page);
    await page.goto('/admin/updates');
    await page.getByRole('button', { name: /^Check (now|again)$/ }).click();
    await expect(page.getByTestId('screen-notice')).toHaveText(`Version ${to} is available and its manifest is verified.`);
    // Cron's facts arrive within a few scheduler runs; until then a check fails and is shown.
    await expect(async () => {
        await page.reload();
        await expect(page.getByTestId('update-now')).toBeVisible({ timeout: 2_000 });
    }).toPass({ timeout: 90_000 });
    await expect(page.getByTestId('update-status')).toHaveAttribute('data-status', 'available');
    await expect(page.getByTestId('update-status-title')).toHaveText(`KomaEngine ${to} is available.`);
    await expect(page.getByTestId('update-problems')).toHaveCount(0);
    await assertPageQuality(page, testInfo, runtimeFailures, `${expectation}-1-ready`);
    await whole.screenshot({ path: testInfo.outputPath(`${expectation}-1a-page.png`) });
    await page.getByTestId('outbound-requests').locator('summary').click();
    await page.getByTestId('all-checks').locator('summary').click();
    await whole.screenshot({ path: testInfo.outputPath(`${expectation}-1b-page-opened.png`) });

    await page.getByTestId('update-now').click();
    const confirm = page.getByTestId('update-confirm');
    await expect(confirm.getByRole('heading', { name: `Update to ${to}?` })).toBeVisible();
    await expect(confirm).toContainText('That copy is not a backup.');
    await assertPageQuality(page, testInfo, runtimeFailures, `${expectation}-2-confirm`);
    await confirm.screenshot({ path: testInfo.outputPath(`${expectation}-2a-confirm-panel.png`) });

    await confirm.getByRole('button', { name: `Update to ${to}` }).click();
    const progress = page.getByTestId('update-progress');
    const outcome = page.getByTestId('update-outcome');
    await expect(page.getByTestId('screen-notice')).toHaveText(`The update to ${to} is requested. This page follows it.`);
    await expect(progress).toBeVisible();
    await expect(progress).toBeInViewport();
    await expect(page.getByTestId('update-progress-title')).toBeFocused();

    // Through maintenance this browser keeps its view (the bypass cookie):
    // a refused poll would be a 503 among the runtime failures.
    await expect(progress.or(outcome)).toHaveAttribute('data-phase', /switching|finishing|rolling_back|rolled_back|done/, { timeout: 180_000 });
    if (await progress.isVisible()) {
        await progress.screenshot({ path: testInfo.outputPath(`${expectation}-3-in-progress.png`), animations: 'disabled' });
    }

    if (expectation === 'done') {
        await expect(outcome).toHaveAttribute('data-phase', 'done', { timeout: 240_000 });
        await expect(page.getByTestId('update-outcome-title')).toHaveText(`Updated to ${to}`);
        await expect(page.getByTestId('update-previous-kept')).toContainText('is kept beside the site as');
        // The finish cleared the cache with the last check's answer.
        await expect(page.getByTestId('update-status')).toHaveAttribute('data-status', /latest|unchecked/);
        await expect(page.getByTestId('update-history-entry').first()).toContainText(`→ ${to}`);
        await expect(page.getByTestId('update-history-entry').first()).toContainText('Updated');
    } else {
        await expect(outcome).toHaveAttribute('data-phase', 'rolled_back', { timeout: 300_000 });
        await expect(page.getByTestId('update-outcome-title')).toHaveText(`The update to ${to} was rolled back`);
        await expect(page.getByTestId('update-outcome-error')).toContainText('The update smoke migration fails on purpose.');
        await expect(page.getByTestId('update-history-entry').first()).toContainText('Rolled back');
    }
    await expect(progress).toHaveCount(0);
    // The finish also cleared cron's report: the page waits for cron's next
    // run instead of listing problems, and refreshes until it has reported.
    await expect(page.getByTestId('update-waiting-cron')).toHaveCount(0, { timeout: 90_000 });
    await expect(page.getByTestId('update-problems')).toHaveCount(0);

    await page.reload();
    await assertPageQuality(page, testInfo, runtimeFailures, `${expectation}-4-result`);
    await whole.screenshot({ path: testInfo.outputPath(`${expectation}-4a-page.png`) });
    await outcome.locator('summary').click();
    await page.getByTestId('update-history-entry').first().locator('summary').click();
    await whole.screenshot({ path: testInfo.outputPath(`${expectation}-4b-page-steps.png`) });

    // Dismissed, the notice goes; the history keeps the update.
    await page.getByTestId('update-outcome-dismiss').click();
    await expect(outcome).toHaveCount(0);
    await expect(page.getByTestId('update-history-entry').first()).toContainText(`→ ${to}`);
    await assertPageQuality(page, testInfo, runtimeFailures, `${expectation}-5-dismissed`);
    await whole.screenshot({ path: testInfo.outputPath(`${expectation}-5-page-dismissed.png`) });

    // Maintenance is over for everyone: a browser without the cookie sees the site.
    const visitor = await browser.newContext();
    const response = await (await visitor.newPage()).goto('/');
    expect(response.status()).toBe(200);
    await visitor.close();
});
