import { type Locator, type Page } from '@playwright/test';
import { expect, test, uid, urls } from '../fixtures';

/*
 * Contracts & warranties (v1.56.0): what runs in a workspace. A contract is added, shows what happens next and
 * what it costs, is found again, cancelled and deleted; a warranty has its own form, its own words and reminders
 * the person designs and stops; a private collection is only for the people invited to it.
 *
 * The seeded owner is shared by parallel tests: every journey works in its own collection (the overview is
 * about the open collection) and never reads totals of "All contracts".
 */

const CONTRACTS = `${urls.workspace()}/contracts`;
const MEMBER = 'Max Member';

const contractList = (page: Page) => page.getByRole('list', { name: 'Contracts and warranties' });
const row = (page: Page, name: string) => contractList(page).getByRole('listitem').filter({ hasText: name });

/** A day `days` from now as the date fields take it. Counted in UTC: assertions about "in N days" allow a day either way. */
const dayFromNow = (days: number) => new Date(Date.now() + days * 86_400_000).toISOString().slice(0, 10);

/** Create a (private) collection; resolves on its page, returns its uuid. */
async function createCollection(page: Page, name: string): Promise<string> {
    await page.goto(CONTRACTS);
    await page.getByRole('button', { name: 'New collection', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'New collection' });
    await dialog.getByLabel('Name').fill(name);
    await dialog.getByRole('button', { name: 'Create collection', exact: true }).click();
    await expect(page.getByRole('heading', { name, level: 2 })).toBeVisible();
    const uuid = new URL(page.url()).searchParams.get('in') ?? '';
    expect(uuid, 'the collection in the URL').toMatch(/^[0-9a-f-]{36}$/);
    return uuid;
}

/** Choose an option of one of the dialog's selects. */
async function choose(page: Page, dialog: Locator, label: string, option: string): Promise<void> {
    await dialog.getByRole('combobox', { name: label, exact: true }).click();
    await page.getByRole('option', { name: option, exact: true }).click();
}

/** Open "New contract" / "New warranty", let `fill` complete the form, save; resolves when the entry is listed. */
async function addContract(page: Page, name: string, fill?: (dialog: Locator) => Promise<void>, kind: 'contract' | 'warranty' = 'contract'): Promise<void> {
    await page.getByRole('button', { name: `New ${kind}`, exact: true }).click();
    const dialog = page.getByRole('dialog', { name: `New ${kind}` });
    await dialog.getByLabel(kind === 'warranty' ? 'Product' : 'Name').fill(name);
    await fill?.(dialog);
    await dialog.getByRole('button', { name: `Add ${kind}`, exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(row(page, name)).toBeVisible();
}

/** Do something that changes an entry (or stops / resumes its reminders); resolves when the server has answered. */
async function saved(page: Page, action: () => Promise<void>): Promise<void> {
    const response = page.waitForResponse((r) => ['PUT', 'DELETE', 'POST'].includes(r.request().method()) && /\/contracts\/[0-9a-f-]{36}(\/reminders\/(stop|resume))?$/.test(new URL(r.url()).pathname));
    await action();
    expect((await response).status()).toBeLessThan(400);
}

/** The address of a listed contract (the page's own props after a full load: rows open in a dialog, they are no links). */
async function contractPath(page: Page, name: string): Promise<string> {
    await page.reload();
    await expect(row(page, name)).toBeVisible();
    const contracts = await page.locator('#app').evaluate((el) => JSON.parse((el as HTMLElement).dataset.page ?? '{}').props.contracts as { name: string; show_url: string }[]);
    const found = contracts.find((contract) => contract.name === name);
    expect(found, `"${name}" in the page's contracts`).toBeTruthy();
    return new URL(found!.show_url).pathname;
}

test.describe('contracts', () => {
    test('a contract is added, shows what happens next and what it costs, and is found again', async ({ page }) => {
        const collection = uid('Subscriptions');
        const name = uid('Cloud server');
        await createCollection(page, collection);
        await expect(page.getByText('Nothing here yet')).toBeVisible();

        await addContract(page, name, async (dialog) => {
            // a new contract goes where the reader is, and is paid monthly unless said otherwise
            await expect(dialog.getByRole('combobox', { name: 'Collection', exact: true })).toHaveText(collection);
            await expect(dialog.getByRole('combobox', { name: 'Paid', exact: true })).toHaveText('Monthly');
            // there are no categories: collections are how things are sorted
            await expect(dialog.getByRole('combobox', { name: 'Category' })).toHaveCount(0);

            await dialog.getByLabel('Provider').fill('Hetzner');
            await dialog.getByLabel('Amount').fill('12.90');
            await choose(page, dialog, 'Currency', 'EUR');
            await dialog.getByLabel('Current term ends on').fill(dayFromNow(20));
            await dialog.getByLabel(/Renews automatically/).check();
        });

        // the row: who, how much, what happens next
        await expect(row(page, name)).toContainText('Hetzner');
        await expect(row(page, name)).toContainText(/12[.,]90/);
        await expect(row(page, name)).toContainText(/154[.,]80/);
        await expect(row(page, name)).toContainText(/Renews in (19|20|21) days/);
        // the overview is about this collection: one contract running, its cost as a side note, and it is next to act on
        const overview = page.getByRole('region', { name: `Overview of ${collection}` });
        await expect(overview).toContainText('1 contract running · 0 warranties valid');
        await expect(overview).toContainText(/12[.,]90/);
        await expect(overview).toContainText(/154[.,]80/);
        await expect(overview.getByRole('list', { name: 'Next to act on' })).toContainText(name);

        // it is kept
        await page.reload();
        await expect(row(page, name)).toContainText(/Renews in (19|20|21) days/);

        // a notice period turns "renews" into a last day to cancel
        await row(page, name).getByRole('button', { name: new RegExp(name) }).first().click();
        const edit = page.getByRole('dialog', { name: 'Edit contract' });
        await expect(edit.getByLabel('Name')).toHaveValue(name);
        await expect(edit.getByLabel('Provider')).toHaveValue('Hetzner');
        await expect(edit.getByLabel('Amount')).toHaveValue('12.9');
        await edit.getByLabel('Notice period in days').fill('7');
        await saved(page, () => edit.getByRole('button', { name: 'Save', exact: true }).click());
        await expect(edit).toBeHidden();
        await expect(row(page, name)).toContainText(/Cancel by /);

        // the kind filter: it is a contract, not a warranty
        await page.getByRole('list', { name: 'Kinds' }).getByRole('link', { name: /Warranties/ }).click();
        await expect(page).toHaveURL(/kind=warranty/);
        await expect(page.getByText('Nothing matches')).toBeVisible();
        await page.getByRole('list', { name: 'Kinds' }).getByRole('link', { name: /Contracts/ }).click();
        await expect(page).toHaveURL(/kind=contract/);
        await expect(row(page, name)).toBeVisible();

        // found across everything, by words
        await page.getByRole('link', { name: /Everything/ }).click();
        await expect(page.getByRole('heading', { name: 'Everything', level: 2 })).toBeVisible();
        await page.getByRole('link', { name: 'Show contracts and warranties' }).click();
        // the page without the filter is rendered (not only its address changed) before anything is typed
        await expect(page.getByRole('link', { name: 'Show contracts and warranties' })).toHaveCount(0);
        await page.getByRole('searchbox', { name: 'Search contracts and warranties' }).fill(name.toLowerCase());
        await expect(page).toHaveURL(/q=cloud/);
        await expect(contractList(page).getByRole('listitem')).toHaveCount(1);
        await expect(row(page, name)).toContainText(collection);
        await page.getByRole('searchbox', { name: 'Search contracts and warranties' }).fill(uid('nothing'));
        await expect(page.getByText('Nothing matches')).toBeVisible();
    });

    test('a contract is cancelled, runs again and is deleted', async ({ page }) => {
        const collection = uid('Household');
        const name = uid('Gym');
        const uuid = await createCollection(page, collection);
        await addContract(page, name, async (dialog) => {
            await dialog.getByLabel('Current term ends on').fill(dayFromNow(40));
            await dialog.getByLabel(/Renews automatically/).check();
        });
        await expect(row(page, name)).toContainText(/Renews in (39|40|41) days/);
        await expect(row(page, name)).toContainText('No cost given');

        await row(page, name).getByRole('button', { name: `${name}: more` }).click();
        await saved(page, () => page.getByRole('menuitem', { name: 'Mark as cancelled' }).click());
        await expect(row(page, name)).toContainText(/Cancelled, ends /);
        // nothing to decide any more
        await expect(page.getByRole('region', { name: `Overview of ${collection}` })).toContainText('Nothing in the next 60 days.');

        await row(page, name).getByRole('button', { name: `${name}: more` }).click();
        await saved(page, () => page.getByRole('menuitem', { name: 'Not cancelled after all' }).click());
        await expect(row(page, name)).toContainText(/Renews in (39|40|41) days/);

        await row(page, name).getByRole('button', { name: `${name}: more` }).click();
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toContainText(`Delete “${name}”?`);
        await saved(page, () => confirm.getByRole('button', { name: 'Delete contract' }).click());
        await expect(row(page, name)).toHaveCount(0);
        await expect(page).toHaveURL(new RegExp(`in=${uuid}`));
        await expect(page.getByText('Nothing here yet')).toBeVisible();
    });

    test('a warranty has its own form and words, and reminders that are designed and stopped', async ({ page }) => {
        const collection = uid('Devices');
        const name = uid('Dishwasher');
        await createCollection(page, collection);
        await addContract(page, name, async (dialog) => {
            await dialog.getByLabel('Bought from').fill('MediaMarkt');
            await dialog.getByLabel('Warranty until').fill(dayFromNow(400));
            await dialog.getByLabel('Price').fill('499');
            await choose(page, dialog, 'Currency', 'EUR');
            // nothing of a contract: no billing cycle, no renewal, no notice period
            await expect(dialog.getByRole('combobox', { name: 'Paid', exact: true })).toHaveCount(0);
            await expect(dialog.getByLabel(/Renews automatically/)).toHaveCount(0);
            await expect(dialog.getByLabel('Notice period in days')).toHaveCount(0);
            // switching the reminder on offers a series: 3 months before, 5 of them, every 3 days
            await dialog.getByLabel(/Remind me before the warranty ends/).check();
            await expect(dialog.getByLabel('First reminder', { exact: true })).toHaveValue('3');
            await expect(dialog.getByRole('combobox', { name: 'Unit of the first reminder' })).toHaveText('months before');
            await expect(dialog.getByLabel('How many reminders')).toHaveValue('5');
            await expect(dialog.getByLabel('Every … days')).toHaveValue('3');
            await expect(dialog.getByRole('note')).toContainText('3 months before, then every 3 days, 5 in total');
        }, 'warranty');

        // far away it is a fact; the price is no running cost
        await expect(row(page, name)).toContainText('MediaMarkt');
        await expect(row(page, name)).toContainText(/Warranty until /);
        await expect(row(page, name)).toContainText(/499/);
        const overview = page.getByRole('region', { name: `Overview of ${collection}` });
        await expect(overview).toContainText('0 contracts running · 1 warranty valid');
        await expect(overview).toContainText('Nothing stops running soon.');
        await expect(overview).not.toContainText('per month');

        // the kind filter
        await page.getByRole('list', { name: 'Kinds' }).getByRole('link', { name: /Contracts/ }).click();
        await expect(page.getByText('Nothing matches')).toBeVisible();
        await page.getByRole('list', { name: 'Kinds' }).getByRole('link', { name: /Warranties/ }).click();
        await expect(page).toHaveURL(/kind=warranty/);
        await expect(row(page, name)).toBeVisible();

        // it ends soon: now it is news, counted as ending, and next to act on
        await row(page, name).getByRole('button', { name: new RegExp(name) }).first().click();
        const edit = page.getByRole('dialog', { name: 'Edit warranty' });
        await expect(edit.getByLabel('Product')).toHaveValue(name);
        await edit.getByLabel('Warranty until').fill(dayFromNow(20));
        // the first reminder a week before: still ahead, so nothing is due while this test runs
        await edit.getByLabel('First reminder', { exact: true }).fill('1');
        await choose(page, edit, 'Unit of the first reminder', 'weeks before');
        await saved(page, () => edit.getByRole('button', { name: 'Save', exact: true }).click());
        await expect(edit).toBeHidden();
        await expect(row(page, name)).toContainText(/Warranty ends in (19|20|21) days/);
        await expect(overview).toContainText('0 contracts · 1 warranty');
        await expect(overview.getByRole('list', { name: 'Next to act on' })).toContainText(name);

        // the reminders of this term are running: they are stopped, and switched on again
        await row(page, name).getByRole('button', { name: new RegExp(name) }).first().click();
        const reminders = edit.getByRole('status', { name: 'Reminders of this term' });
        // 5 were asked for, a week before, every 3 days: three of them fit before the warranty ends
        await expect(reminders).toContainText(/Reminders: 3 reminders, next on /);
        await saved(page, () => reminders.getByRole('button', { name: 'Stop reminding me', exact: true }).click());
        await expect(reminders).toContainText('Stopped for this term');
        await saved(page, () => reminders.getByRole('button', { name: 'Remind me again', exact: true }).click());
        await expect(reminders).toContainText(/3 reminders, next on /);
        await expect(reminders.getByRole('button', { name: 'Stop reminding me', exact: true })).toBeVisible();
    });

    test('a private collection is only for the people invited to it', async ({ page, memberPage }) => {
        const collection = uid('Leases');
        const name = uid('Office lease');
        const uuid = await createCollection(page, collection);
        await addContract(page, name, async (dialog) => {
            await dialog.getByLabel('Provider').fill('Hausverwaltung Nord');
        });
        const contractUrl = await contractPath(page, name);

        // someone who is not invited: no collection, no contract
        await memberPage.goto(CONTRACTS);
        await expect(memberPage.getByRole('heading', { name: 'Contracts & warranties', level: 1 })).toBeVisible();
        await expect(memberPage.getByRole('link', { name: new RegExp(collection) })).toHaveCount(0);
        await expect(memberPage.getByText(name)).toHaveCount(0);
        expect((await memberPage.request.get(contractUrl)).status()).toBe(404);
        expect((await memberPage.request.get(`${CONTRACTS}?in=${uuid}`)).status()).toBe(404);

        // the owner invites them as a reader
        await page.goto(`${CONTRACTS}?in=${uuid}`);
        await page.getByRole('button', { name: 'Share', exact: true }).click();
        const people = page.getByRole('dialog', { name: `People in “${collection}”` });
        await people.getByRole('combobox', { name: 'Person to invite' }).click();
        await page.getByRole('option', { name: new RegExp(MEMBER) }).click();
        await people.getByRole('button', { name: 'Invite', exact: true }).click();
        await expect(people.getByRole('combobox', { name: `Role of ${MEMBER}` })).toHaveText('Can read');

        // now they read it, and change nothing: the link to the contract opens its details
        await memberPage.goto(CONTRACTS);
        await memberPage.getByRole('list', { name: 'Collections' }).getByRole('link', { name: new RegExp(collection) }).click();
        await expect(memberPage.getByRole('heading', { name: collection, level: 2 })).toBeVisible();
        await expect(memberPage.getByRole('button', { name: 'New contract', exact: true })).toHaveCount(0);
        await expect(row(memberPage, name).getByRole('button', { name: `${name}: more` })).toHaveCount(0);
        await memberPage.goto(contractUrl);
        const details = memberPage.getByRole('dialog', { name });
        await expect(details).toContainText('Hausverwaltung Nord');
        await expect(details).toContainText('You can read this contract.');
        await expect(details.getByRole('button', { name: 'Save', exact: true })).toHaveCount(0);
        await details.getByRole('button', { name: 'Close', exact: true }).first().click();
        // closing goes back to the list the contract is in
        await expect(memberPage).toHaveURL(new RegExp(`/contracts\\?in=${uuid}`));

        // deleting the collection takes its contract along, after saying so
        await page.keyboard.press('Escape');
        await page.getByRole('button', { name: 'Collection: more' }).click();
        await page.getByRole('menuitem', { name: 'Delete collection' }).click();
        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toContainText('This also deletes the 1 entry in it');
        await confirm.getByRole('button', { name: 'Delete collection and what is in it' }).click();
        await expect(page.getByRole('heading', { name: 'Everything', level: 2 })).toBeVisible();
        await expect(page.getByRole('link', { name: new RegExp(collection) })).toHaveCount(0);
        expect((await page.request.get(contractUrl)).status()).toBe(404);
    });
});
