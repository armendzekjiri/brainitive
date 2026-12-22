import { expect, test, uid, urls } from '../fixtures';
import { createDocPage } from '../helpers/custom-sidebar';
import { createBlankProject } from '../helpers/workspaces-projects';

/* Outline-like documents (BRAI-466): one typeface for title and body, and the page header fades
   while you write and comes back when you move the mouse. */
test('a document uses one typeface and fades the header while typing', async ({ page }) => {
    const project = await createBlankProject(page, 'e2e-workspace');
    const name = await createDocPage(page, project.slug, uid('Calm doc'));

    await page.goto(urls.project(project.slug));
    await page.getByRole('link', { name: new RegExp(name) }).first().click();
    await expect(page).toHaveURL(/\/pages\//);

    // a new page opens in the editor
    const body = page.locator('.lexical-doc');
    await expect(body).toBeVisible();

    const fontOf = (selector: string) => page.locator(selector).first().evaluate((el) => getComputedStyle(el).fontFamily);
    expect(await fontOf('.doc-title')).toMatch(/^"?Inter/);
    expect(await fontOf('.lexical-doc')).toMatch(/^"?Inter/);

    const header = page.getByTestId('page-header');
    await expect(header).toHaveAttribute('data-focus-mode', 'off');

    // With the realtime server (dev) the editor becomes editable once it is connected; keys typed
    // before that are app shortcuts ("n" opened the Create dialog there).
    const editor = page.locator('.lexical-editor-content[contenteditable="true"]');
    await editor.click();
    await expect(editor).toBeFocused();
    await page.keyboard.type('Writing without distractions');
    await expect(header).toHaveAttribute('data-focus-mode', 'on');
    await expect.poll(() => header.evaluate((el) => getComputedStyle(el).opacity)).toBe('0');

    await page.mouse.move(200, 300);
    await page.mouse.move(240, 340);
    await expect(header).toHaveAttribute('data-focus-mode', 'off');
    await expect.poll(() => header.evaluate((el) => getComputedStyle(el).opacity)).toBe('1');
});
