import { expect, test, urls } from '../fixtures';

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

test('a normal browser keeps the web chrome', async ({ page }) => {
    await page.goto(urls.workspace());

    await expect(page.locator('html')).not.toHaveClass(/\bdesktop\b/);
    await expect(page.getByPlaceholder('Search...')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Capture' })).toBeVisible();
});
