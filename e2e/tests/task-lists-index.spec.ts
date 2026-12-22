import { expect, test, uid, urls } from '../fixtures';
import { createBlankProject } from '../helpers/workspaces-projects';
import { request } from '../helpers/workload';

/*
 * The project's lists overview: the address above a list (…/task-lists) used to be an error page.
 * It lists every task list with its progress, opens them, creates a new one, and the list page's
 * breadcrumb leads back to it. Runs in a fresh project.
 */

const WS = 'e2e-workspace';

test('lists overview: progress per list, open one, come back through the breadcrumb, create another', async ({ page }) => {
    const project = await createBlankProject(page, WS);
    const base = urls.project(project.slug, WS);
    const name = uid('Launch checklist');
    const created = await request(page, 'POST', `${base}/task-lists`, { name, description: 'Before we go live' });
    expect([200, 302]).toContain(created.status());

    // the address itself works, also for somebody who types it
    await page.goto(`${base}/task-lists`);
    await expect(page.getByRole('heading', { level: 1, name: 'Lists' })).toBeVisible();
    const lists = page.getByRole('list', { name: 'Lists' });
    const row = lists.getByRole('link', { name: new RegExp(name) });
    await expect(row).toContainText('No tasks yet');

    // open it, add two tasks, finish one
    await row.click();
    await expect(page.getByRole('heading', { level: 1, name })).toBeVisible();
    await page.getByRole('button', { name: 'Add task' }).click();
    const input = page.getByLabel('Task name');
    for (const title of ['Write the release notes', 'Send the announcement']) {
        await input.fill(title);
        await input.press('Enter');
        await expect(page.getByRole('button', { name: `Complete “${title}”` })).toBeVisible();
    }
    const done = page.waitForResponse((r) => r.request().method() === 'PATCH' && r.url().includes('/items/'));
    await page.getByRole('button', { name: 'Complete “Write the release notes”' }).click();
    await done;

    // the breadcrumb leads back; the overview shows the progress
    await page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'Lists', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`${base}/task-lists$`));
    await expect(lists.getByRole('link', { name: new RegExp(name) })).toContainText('1 of 2 done');

    // create another list from here: it opens
    const second = uid('Retro actions');
    await page.getByRole('button', { name: 'New list' }).click();
    const dialog = page.getByRole('dialog', { name: 'Create List' });
    await dialog.getByLabel('List Name').fill(second);
    await dialog.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(page.getByRole('heading', { level: 1, name: second })).toBeVisible();
});
