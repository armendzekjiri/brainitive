import { type Locator, type Page } from '@playwright/test';
import { expect, test, uid, urls } from '../fixtures';
import { createBlankProject } from '../helpers/workspaces-projects';
import { sidebar } from '../helpers/custom-sidebar';
import { request } from '../helpers/workload';

/*
 * The menu on boards and lists in the sidebar (GitHub #155, second part): on the row's ⋯ and on
 * right-click — Open, Open in new tab, Copy link, Pin, Rename…, Settings, Delete — with the
 * project's permissions. Plans, helpdesks and lead forms use the same menu (PHPUnit covers their
 * permission flags). Journeys that change something run in a fresh project.
 */

const WS = 'e2e-workspace';

/** The sidebar row of a board / list: the list item around its link. */
const row = (page: Page, name: string): Locator =>
    sidebar(page).getByRole('listitem').filter({ has: page.getByRole('link', { name, exact: true }) }).first();

async function openMenu(page: Page, name: string): Promise<Locator> {
    await row(page, name).hover();
    await row(page, name).getByRole('button', { name: `More actions for ${name}`, exact: true }).click();
    const menu = page.getByRole('menu');
    await expect(menu).toBeVisible();
    return menu;
}

test.describe('sidebar menu on boards and lists', () => {
    test('rename a board from its ⋯: the sidebar and the open board show the new name', async ({ page }) => {
        await createBlankProject(page, WS);
        const name = uid('Sprint board');

        const menu = await openMenu(page, 'Main Board');
        await expect(menu.getByRole('menuitem')).toHaveText(['Open', 'Open in new tab', 'Copy link', 'Pin to sidebar', 'Rename…', 'Settings', 'Delete']);
        await menu.getByRole('menuitem', { name: 'Rename…' }).click();
        const dialog = page.getByRole('dialog', { name: 'Rename board' });
        await dialog.getByLabel('Name').fill(name);
        await dialog.getByRole('button', { name: 'Rename', exact: true }).click();
        await expect(dialog).toBeHidden();

        await expect(sidebar(page).getByRole('link', { name, exact: true })).toBeVisible();
        await expect(page.getByRole('heading', { level: 1, name })).toBeVisible();
    });

    test('a list: rename it while it is open (its address follows), then delete it from right-click', async ({ page }) => {
        const project = await createBlankProject(page, WS);
        const base = urls.project(project.slug, WS);
        const old = uid('Shopping');
        const next = uid('Groceries');
        const created = await request(page, 'POST', `${base}/task-lists`, { name: old });
        expect([200, 302]).toContain(created.status());

        await page.goto(base);
        await sidebar(page).getByRole('link', { name: old, exact: true }).click();
        await expect(page.getByRole('heading', { level: 1, name: old })).toBeVisible();
        const oldUrl = page.url();

        const menu = await openMenu(page, old);
        // lists have no settings page and no duplicate
        await expect(menu.getByRole('menuitem')).toHaveText(['Open', 'Open in new tab', 'Copy link', 'Pin to sidebar', 'Rename…', 'Delete']);
        await menu.getByRole('menuitem', { name: 'Rename…' }).click();
        const dialog = page.getByRole('dialog', { name: 'Rename list' });
        await dialog.getByLabel('Name').fill(next);
        await dialog.getByRole('button', { name: 'Rename', exact: true }).click();
        await expect(page.getByRole('heading', { level: 1, name: next })).toBeVisible();
        expect(page.url()).not.toBe(oldUrl);

        // right-click → Delete asks first; Cancel keeps it
        await row(page, next).click({ button: 'right' });
        await page.getByRole('menuitem', { name: 'Delete', exact: true }).click();
        const confirm = page.getByRole('alertdialog', { name: 'Delete this list?' });
        await expect(confirm).toContainText(next);
        await confirm.getByRole('button', { name: 'Cancel', exact: true }).click();
        await expect(sidebar(page).getByRole('link', { name: next, exact: true })).toBeVisible();

        await row(page, next).click({ button: 'right' });
        await page.getByRole('menuitem', { name: 'Delete', exact: true }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Delete', exact: true }).click();
        // it was the open page: the project opens, and the row is gone
        await expect(page).toHaveURL(new RegExp(`${base}$`));
        await expect(sidebar(page).getByRole('link', { name: next, exact: true })).toHaveCount(0);
    });

    test('a project editor can rename but not delete', async ({ memberPage }) => {
        await memberPage.goto(urls.board());
        const menu = await openMenu(memberPage, 'Main Board');
        await expect(menu.getByRole('menuitem', { name: 'Rename…' })).toBeVisible();
        await expect(menu.getByRole('menuitem', { name: 'Settings' })).toBeVisible();
        await expect(menu.getByRole('menuitem', { name: 'Delete' })).toHaveCount(0);
    });
});
