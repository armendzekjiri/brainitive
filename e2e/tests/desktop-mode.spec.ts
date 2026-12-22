import type { Page } from '@playwright/test';
import { expect, test, uid, urls } from '../fixtures';
import { boardCard, createIssue } from '../helpers/leads-plans-search';

/* Inside Brainitive Desktop (BRAI-467) the web app marks <html> and drops the web chrome the
   shell offers natively; a normal browser keeps everything. */
const DESKTOP_UA =
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) BrainitiveGlass/1 BrainitiveDesktop/1.0.2';

test.describe('in the desktop app', () => {
    test.use({ userAgent: DESKTOP_UA });

    test('the web app runs in desktop mode', async ({ page }) => {
        await page.goto(urls.workspace());

        const html = page.locator('html');
        await expect(html).toHaveClass(/\bdesktop\b/);
        await expect(html).toHaveClass(/\bdesktop-macos\b/);
        await expect(html).toHaveClass(/\bdesktop-glass\b/);

        // ⌘K, Capture and the theme live in the native shell
        await expect(page.getByPlaceholder('Search...')).toBeHidden();
        await expect(page.getByRole('button', { name: 'Capture' })).toBeHidden();
        await expect(page.getByRole('button', { name: 'Search' })).toBeVisible();

        // controls use the arrow cursor and aren't selectable
        const create = page.getByRole('button', { name: 'Create', exact: true });
        await expect(create).toBeVisible();
        expect(await create.evaluate((el) => getComputedStyle(el).cursor)).toBe('default');
        expect(await create.evaluate((el) => getComputedStyle(el).userSelect)).toBe('none');
    });
});

/* The window/tab title names the product, never the framework ("… - Laravel") — the desktop
   app shows it in its tabs. */
test('the page title ends with the product name', async ({ page }) => {
    await page.goto(urls.workspace());
    // an instance may add a word of its own (dev.brainitive.app is "Brainitive Dev")
    await expect(page).toHaveTitle(/ - Brainitive( \w+)?$/);
});

test('a normal browser keeps the web chrome', async ({ page }) => {
    await page.goto(urls.workspace());

    await expect(page.locator('html')).not.toHaveClass(/\bdesktop\b/);
    await expect(page.getByPlaceholder('Search...')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Capture' })).toBeVisible();
});

/* Quick Look (BRAI-467): inside the macOS desktop app every attachment gets "Preview" (Quick Look
   shows any type); a browser only offers it for types its own viewer shows. */
async function issueWithTextAttachment(page: Page): Promise<void> {
    const title = uid('Quick Look');
    await createIssue(page, title);
    await boardCard(page, title).click();
    const detail = page.getByRole('dialog').filter({ hasText: title });
    await detail.locator('input[type="file"]').first().setInputFiles({
        name: 'notes.txt',
        mimeType: 'text/plain',
        buffer: Buffer.from('meeting notes'),
    });
    await expect(detail.getByText('notes.txt')).toBeVisible();
}

test.describe('Quick Look in the desktop app', () => {
    test.use({ userAgent: DESKTOP_UA });

    test('every attachment offers Preview', async ({ page }) => {
        await issueWithTextAttachment(page);
        const row = page.getByText('notes.txt').locator('xpath=ancestor::div[contains(@class, "group")][1]');
        await expect(row.getByTitle('Preview')).toHaveCount(1);
    });
});

test('a browser offers Preview only for types it can show', async ({ page }) => {
    await issueWithTextAttachment(page);
    const row = page.getByText('notes.txt').locator('xpath=ancestor::div[contains(@class, "group")][1]');
    await expect(row.getByTitle('Download')).toHaveCount(1);
    await expect(row.getByTitle('Preview')).toHaveCount(0);
});
