import { expect, test, uid, urls } from '../fixtures';
import { createBlankProject } from '../helpers/workspaces-projects';
import { createDocPage } from '../helpers/custom-sidebar';

/*
 * The workspace home: its tabs (Pages, Lists, Bookmarks, Snippets) and the links in them. The Pages
 * tab used to link to /pages/{id}, which is an error page on PostgreSQL: pages open by their uuid.
 */
test('a page listed on the workspace home opens from there', async ({ page }) => {
    const project = await createBlankProject(page, 'e2e-workspace');
    const name = await createDocPage(page, project.slug, uid('Release plan'));

    await page.goto(urls.workspace());
    await expect(page.getByRole('tab', { name: /^Pages/ })).toHaveAttribute('aria-selected', 'true');
    await page.getByRole('tabpanel').getByRole('link', { name: new RegExp(name) }).click();

    await expect(page).toHaveURL(/\/pages\/[0-9a-f]{8}-[0-9a-f-]{27}$/);
    await expect(page.locator('.doc-title').first()).toBeVisible();
    await expect(page.locator('.doc-title').first()).toContainText(name);

    // the other tabs switch in place
    await page.goto(urls.workspace());
    await page.getByRole('tab', { name: /^Lists/ }).click();
    await expect(page.getByRole('tab', { name: /^Lists/ })).toHaveAttribute('aria-selected', 'true');
});
