import { type Page } from '@playwright/test';
import { expect, test, uid, urls } from '../fixtures';
import { createCard } from '../helpers/boards';
import { createBlankProject, createWorkspace } from '../helpers/workspaces-projects';

/*
 * Filters and the dashboard (v1.56.0). Filters: search issues with rows of conditions or with a query in the
 * filter language, and keep the search. Dashboard: a person's own page of widgets in a workspace.
 *
 * A dashboard is one layout per person and workspace, saved as a whole — and every journey here runs as the
 * same seeded owner. So each journey works in a workspace of its own: nothing another test does can touch it.
 */

const widget = (page: Page, title: string) => page.getByRole('article', { name: title, exact: true });

/** A new workspace with one project and these issues (in "To Do"); resolves on the project's board. */
async function workspaceWithIssues(page: Page, titles: string[]): Promise<{ slug: string; name: string }> {
    const workspace = await createWorkspace(page, uid('Dash'));
    await createBlankProject(page, workspace.slug);
    for (const title of titles) await createCard(page, title);
    return workspace;
}

test.describe('filters and dashboard', () => {
    test('issues are found with the builder and with a query, and a search is kept', async ({ page }) => {
        const [login, checkout] = [uid('Login page'), uid('Checkout')];
        const workspace = await workspaceWithIssues(page, [login, checkout]);
        const table = page.getByRole('table', { name: 'Issues' });

        // the page opens on "My open issues": nothing is assigned yet
        await page.goto(`${urls.workspace(workspace.slug)}/filters`);
        await expect(page.getByRole('heading', { name: 'My open issues', level: 2 })).toBeVisible();
        await expect(page.getByText('No issues match.')).toBeVisible();

        // a ready-made filter
        await page.getByRole('link', { name: 'All issues', exact: true }).click();
        await expect(page.getByText('2 issues')).toBeVisible();
        await expect(table.getByRole('link', { name: login })).toBeVisible();

        // the builder: one condition, and the same search shown as text underneath
        await page.getByRole('button', { name: 'Add a condition' }).click();
        await page.getByRole('combobox', { name: 'Field of condition 1' }).click();
        await page.getByRole('option', { name: 'Title', exact: true }).click();
        await page.getByRole('textbox', { name: 'Value of condition 1' }).fill('login');
        await expect(page.getByText('1 issue', { exact: true })).toBeVisible();
        await expect(table.getByRole('link', { name: login })).toBeVisible();
        await expect(table.getByRole('link', { name: checkout })).toHaveCount(0);
        await expect(page.getByText('title ~ login ORDER BY updated DESC', { exact: true })).toBeVisible();

        // the query view: the same search as text; a mistake is explained, with its place
        await page.getByRole('tab', { name: 'Query' }).click();
        const query = page.getByRole('combobox', { name: 'Filter query' });
        await expect(query).toHaveValue('title ~ login ORDER BY updated DESC');
        await query.fill('title ~');
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await expect(page.getByRole('alert')).toContainText('“title” needs a value here.');
        await query.fill('statusCategory = "to do" AND title !~ login ORDER BY created DESC');
        await query.press('Control+Enter');
        await expect(page.getByText('1 issue', { exact: true })).toBeVisible();
        await expect(table.getByRole('link', { name: checkout })).toBeVisible();
        // a name nothing answers to is said, not an error
        await query.fill('priority = nonsense');
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await expect(page.getByRole('status').filter({ hasText: 'No priority called “nonsense”' })).toBeVisible();

        // keep a search; it is listed and opens again with its query
        await query.fill('title ~ checkout');
        await page.getByRole('button', { name: 'Search', exact: true }).click();
        await expect(table.getByRole('link', { name: checkout })).toBeVisible();
        const name = uid('Checkout work');
        await page.getByRole('button', { name: 'Save as', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Save as a new filter' });
        await dialog.getByLabel('Name').fill(name);
        await dialog.getByRole('button', { name: 'Save filter' }).click();
        await expect(page.getByRole('heading', { name, level: 2 })).toBeVisible();
        await expect(page).toHaveURL(/filter=[0-9a-f-]{36}/);
        await page.getByRole('link', { name: 'All issues', exact: true }).click();
        await expect(page.getByText('2 issues')).toBeVisible();
        await page.getByRole('list', { name: 'My filters' }).getByRole('link', { name }).click();
        await expect(page.getByText('1 issue', { exact: true })).toBeVisible();
        await expect(table.getByRole('link', { name: checkout })).toBeVisible();
    });

    test('a dashboard is filled, arranged and kept', async ({ page }) => {
        const issue = uid('Ship the dashboard');
        // wide enough for a widget's own width to count (below that every widget takes its row)
        await page.setViewportSize({ width: 1440, height: 900 });
        const workspace = await workspaceWithIssues(page, [issue]);
        /** Do something that changes the layout; resolves when the server has stored it. */
        const stored = async (action: () => Promise<void>) => {
            const response = page.waitForResponse((r) => r.request().method() === 'PUT' && new URL(r.url()).pathname.endsWith('/dashboard'));
            await action();
            expect((await response).status()).toBe(200);
        };

        // the first visit has the starter widgets; "Recently updated" already shows the new issue
        await page.goto(`${urls.workspace(workspace.slug)}/dashboard`);
        await expect(page.getByRole('heading', { name: 'Dashboard', level: 1 })).toBeVisible();
        await expect(widget(page, 'Assigned to me')).toContainText('Nothing is assigned to you.');
        await expect(widget(page, 'Recently updated').getByRole('link', { name: new RegExp(issue) })).toBeVisible();
        await expect(widget(page, 'Issues by status')).toContainText('To do');

        // plain view: nothing to drag, resize or remove, and no "Add widget"
        await expect(page.getByRole('button', { name: 'Add widget' })).toHaveCount(0);
        await expect(widget(page, 'Assigned to me').getByRole('separator')).toHaveCount(0);
        await expect(widget(page, 'Assigned to me').getByRole('button', { name: 'Assigned to me: more' })).toHaveCount(0);

        // edit mode; add a filter widget: its settings open, a ready-made filter is chosen
        await page.getByRole('button', { name: 'Edit dashboard' }).click();
        await page.getByRole('button', { name: 'Add widget' }).click();
        const catalog = page.getByRole('dialog', { name: 'Add a widget' });
        await catalog.getByRole('searchbox', { name: 'Search widgets' }).fill('filter results');
        await catalog.getByRole('button', { name: /Filter results/ }).click();
        const settings = page.getByRole('dialog', { name: 'Filter results' });
        await settings.getByLabel('Title').fill('Everything');
        await settings.getByRole('combobox', { name: 'Filter' }).click();
        await page.getByRole('option', { name: 'All issues', exact: true }).click();
        await settings.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(widget(page, 'Everything').getByRole('link', { name: new RegExp(issue) })).toBeVisible();

        // a note, moved to the front and made full width
        await page.getByRole('button', { name: 'Add widget' }).click();
        await catalog.getByRole('button', { name: /^Note/ }).click();
        const note = page.getByRole('dialog', { name: 'Note' });
        await note.getByLabel('Text').fill('Release on Friday');
        await note.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(widget(page, 'Note')).toContainText('Release on Friday');
        const widgets = page.getByRole('list', { name: 'Widgets' }).getByRole('article');
        const count = await widgets.count();
        for (let i = 0; i < count - 1; i++) {
            await widget(page, 'Note').getByRole('button', { name: 'Note: more' }).click();
            await page.getByRole('menuitem', { name: 'Move earlier' }).click();
        }
        await expect(widgets.first()).toHaveAccessibleName('Note');
        await widget(page, 'Note').getByRole('button', { name: 'Note: more' }).click();
        await page.getByRole('menuitemradio', { name: 'Full width' }).click();
        // any width from a quarter to the whole row: the right edge is a handle (arrow keys work too)
        const edge = widget(page, 'Note').getByRole('separator');
        await expect(edge).toHaveAttribute('aria-valuenow', '12');
        await edge.focus();
        await edge.press('ArrowLeft');
        await expect(edge).toHaveAttribute('aria-valuenow', '11');
        // charts are drawn, with their numbers as text beside them
        await expect(widget(page, 'Issues by status').getByRole('img')).toBeVisible();
        await expect(widget(page, 'Issues by status').getByRole('list', { name: 'Counts' })).toContainText('To do');

        // remove one, and everything is still so after a reload
        await widget(page, 'My time this week').getByRole('button', { name: 'My time this week: more' }).click();
        await stored(() => page.getByRole('menuitem', { name: 'Remove' }).click());
        await expect(widget(page, 'My time this week')).toHaveCount(0);
        // a fixed height: the widget's content scrolls inside it
        await widget(page, 'Everything').getByRole('button', { name: 'Everything: more' }).click();
        await stored(() => page.getByRole('menuitemradio', { name: 'Short', exact: true }).click());
        const short = await widget(page, 'Everything').boundingBox();
        expect(short!.height).toBeLessThan(240);
        await page.getByRole('button', { name: 'Done', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Add widget' })).toHaveCount(0);
        await page.reload();
        await expect(widgets.first()).toHaveAccessibleName('Note');
        await expect(widget(page, 'Note')).toContainText('Release on Friday');
        // the width was kept (the edge is only there while editing)
        await page.getByRole('button', { name: 'Edit dashboard' }).click();
        await expect(widget(page, 'Note').getByRole('separator')).toHaveAttribute('aria-valuenow', '11');
        await page.getByRole('button', { name: 'Done', exact: true }).click();
        await expect(widget(page, 'Everything').getByRole('link', { name: new RegExp(issue) })).toBeVisible();
        await expect(widget(page, 'My time this week')).toHaveCount(0);

        // "See all" of a list opens the Filters page with the same search
        await widget(page, 'Everything').getByRole('link', { name: 'See all' }).click();
        await expect(page).toHaveURL(/\/filters\?/);
        await expect(page.getByRole('table', { name: 'Issues' }).getByRole('link', { name: issue })).toBeVisible();
        // Back shows the dashboard as it was left, not as it was first loaded
        await page.goBack();
        await expect(widgets.first()).toHaveAccessibleName('Note');
        await expect(widget(page, 'My time this week')).toHaveCount(0);
        await expect(widget(page, 'Everything')).toBeVisible();

        // the sidebar leads back, and signing in again lands here too
        await page.getByRole('navigation', { name: 'Main' }).getByRole('link', { name: 'Dashboard', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`/workspaces/${workspace.slug}/dashboard$`));
    });
});
