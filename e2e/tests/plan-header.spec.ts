import { expect, test, uid, urls } from '../fixtures';
import { projectSectionAdd } from '../helpers/leads-plans-search';

/* The save status beside a plan's name changes with every edit ("Unsaved changes" → "Saving…" →
   "Saved just now"). It used to have the width of its text, and at some window widths the buttons
   beside it wrapped on and off the title's line with it: the whole chart jumped by a row during a
   save, and a press on a bar landed on the row below (v1.55.1). */
test('a plan’s chart stays where it is while the save status changes', async ({ page }) => {
    await page.goto(urls.project());
    await projectSectionAdd(page, 'Plans').click();
    const dialog = page.getByRole('dialog', { name: 'Create Plan' });
    await dialog.getByPlaceholder('e.g., Roadmap 2027').fill(uid('header-plan'));
    await dialog.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(page).toHaveURL(/\/plans\/[^/]+$/);
    await expect(page.getByRole('button', { name: /^Add row/ })).toBeVisible();

    // every text the status can show, at several window widths: the chart's position per width is one value
    const texts = ['Saving…', 'Unsaved changes', 'Saved just now', 'Saved 12 minutes ago', 'All changes saved', 'Offline — retrying', 'Not saved'];
    for (const width of [1280, 1180, 1100, 1024, 900]) {
        await page.setViewportSize({ width, height: 720 });
        const tops = await page.evaluate((all) => {
            const status = document.querySelector('h1')!.parentElement!.querySelector<HTMLElement>('[aria-live="polite"]')!;
            const label = status.lastElementChild!;
            const addRow = [...document.querySelectorAll('button')].find((b) => /^Add row/.test(b.textContent ?? ''))!;
            return all.map((text) => {
                label.textContent = text;
                return Math.round(addRow.getBoundingClientRect().top);
            });
        }, texts);
        expect(new Set(tops).size, `chart position at ${width}px for ${texts.join(' / ')}: ${tops.join(', ')}`).toBe(1);
    }
});
