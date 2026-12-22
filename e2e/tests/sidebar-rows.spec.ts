import { type Locator, type Page } from '@playwright/test';
import { expect, test, uid, urls } from '../fixtures';
import { createBlankProject } from '../helpers/workspaces-projects';
import { mainNav, sidebar } from '../helpers/custom-sidebar';
import { request } from '../helpers/workload';

/*
 * The sidebar's rows (Outline-style redesign): the row of the page you are on is marked as current
 * (main nav, boards, docs), and a doc with sub-pages opens from its name while its icon expands and
 * collapses it. Every journey that needs pages runs in a fresh project.
 */

const WS = 'e2e-workspace';

interface Created { id: number; uuid: string; name: string }

async function create(page: Page, projectSlug: string, name: string, parent?: Created): Promise<Created> {
    const res = await request(page, 'POST', `${urls.project(projectSlug, WS)}/pages`, { name, type: 'page', parent_id: parent?.id ?? null });
    expect(res.ok(), `create page: ${res.status()}`).toBeTruthy();
    const json = await res.json();
    return { id: json.id, uuid: json.uuid, name };
}

/** The header line of a page in the sidebar tree. */
const row = (page: Page, name: string): Locator =>
    sidebar(page).locator('[data-page-row]').filter({ hasText: name }).first();

test.describe('sidebar rows', () => {
    test('the row of the open page is the current one: Home, then the board', async ({ page }) => {
        await page.goto(urls.workspace());
        await expect(mainNav(page).getByRole('link', { name: 'Home', exact: true })).toHaveAttribute('aria-current', 'page');

        await page.goto(urls.board());
        const board = sidebar(page).getByRole('link', { name: 'Main Board', exact: true }).first();
        await expect(board).toHaveAttribute('aria-current', 'page');
        await expect(mainNav(page).getByRole('link', { name: 'Home', exact: true })).not.toHaveAttribute('aria-current', 'page');
    });

    test('a doc with sub-pages: the icon expands and collapses it, the name opens it and marks it current', async ({ page }) => {
        const project = await createBlankProject(page, WS);
        const handbook = await create(page, project.slug, uid('Handbook'));
        const onboarding = await create(page, project.slug, uid('Onboarding'), handbook);
        await page.goto(urls.project(project.slug, WS));

        // collapsed at first: the sub-page is not in the tree
        const parentRow = row(page, handbook.name);
        await expect(parentRow).toBeVisible();
        await expect(row(page, onboarding.name)).toHaveCount(0);

        await parentRow.getByRole('button', { name: `Expand ${handbook.name}`, exact: true }).click();
        await expect(row(page, onboarding.name)).toBeVisible();
        // expanding did not navigate
        await expect(page).toHaveURL(new RegExp(`${urls.project(project.slug, WS)}$`));

        await parentRow.getByRole('button', { name: `Collapse ${handbook.name}`, exact: true }).click();
        await expect(row(page, onboarding.name)).toHaveCount(0);

        // the name opens the doc; its row becomes the current one and its sub-pages show
        await parentRow.getByRole('link', { name: handbook.name, exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`/pages/${handbook.uuid}`));
        await expect(row(page, handbook.name).getByRole('link', { name: handbook.name, exact: true })).toHaveAttribute('aria-current', 'page');
        await expect(row(page, onboarding.name)).toBeVisible();
        await expect(row(page, onboarding.name).getByRole('link')).not.toHaveAttribute('aria-current', 'page');
    });

    test('row actions lie over the end of the row and show on hover', async ({ page }) => {
        const project = await createBlankProject(page, WS);
        const doc = await create(page, project.slug, uid('Release notes'));
        await page.goto(urls.project(project.slug, WS));

        const docRow = row(page, doc.name);
        const more = docRow.getByRole('button', { name: `More actions for ${doc.name}`, exact: true });
        await expect(more).toHaveCSS('opacity', '0');
        await docRow.hover();
        await expect(more).toHaveCSS('opacity', '1');
        await more.click();
        await expect(page.getByRole('menu')).toBeVisible();
    });
});
