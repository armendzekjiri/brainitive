import { type Page } from '@playwright/test';
import { expect, test, uid, urls } from '../fixtures';

/*
 * Documents (v1.56.0): the workspace's paperless archive. An upload lands in the uploader's private inbox,
 * is described (sender, date, tags), filed into a collection and found again; a private collection is only
 * for the people invited to it; "Scan pages" turns pictures into one PDF document.
 *
 * Reading the text needs programs on the server (pdftotext, tesseract) that CI does not have, so these
 * journeys never depend on a document's text.
 */

const DOCUMENTS = `${urls.workspace()}/documents`;
const MEMBER = 'Max Member';
const PDF = Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n');
// a one-pixel PNG: the scan dialog turns every picture into a JPEG page
const PICTURE = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');

const documentList = (page: Page) => page.getByRole('list', { name: 'Documents' });

/** Upload a one-page PDF into the open view; resolves when its row is listed. */
async function uploadPdf(page: Page, title: string): Promise<void> {
    await page.getByTestId('document-files').setInputFiles({ name: `${title}.pdf`, mimeType: 'application/pdf', buffer: Buffer.concat([PDF, Buffer.from(`% ${title}\n`)]) });
    await expect(documentList(page).getByRole('link', { name: new RegExp(title) })).toBeVisible();
}

/** Do something that saves a field of the open document; resolves when the server has answered. */
async function saved(page: Page, action: () => Promise<void>): Promise<void> {
    const response = page.waitForResponse((r) => r.request().method() === 'PUT' && /\/documents\/[0-9a-f-]{36}$/.test(new URL(r.url()).pathname));
    await action();
    expect((await response).status()).toBeLessThan(400);
}

/** Create a (private) collection; resolves on its page, returns its uuid. */
async function createCollection(page: Page, name: string): Promise<string> {
    await page.goto(DOCUMENTS);
    await page.getByRole('button', { name: 'New collection', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'New collection' });
    await dialog.getByLabel('Name').fill(name);
    await dialog.getByRole('button', { name: 'Create collection', exact: true }).click();
    await expect(page.getByRole('heading', { name, level: 2 })).toBeVisible();
    const uuid = new URL(page.url()).searchParams.get('in') ?? '';
    expect(uuid, 'the collection in the URL').toMatch(/^[0-9a-f-]{36}$/);
    return uuid;
}

test.describe('documents', () => {
    test('a document is uploaded, described, filed into a collection and found again', async ({ page }) => {
        const collection = uid('Invoices');
        const title = uid('Electricity bill');
        const tag = uid('tax');
        await createCollection(page, collection);

        // an upload from the inbox lands in the inbox, which only its owner sees
        await page.goto(`${DOCUMENTS}?in=inbox`);
        await expect(page.getByText('Only you can see your inbox.')).toBeVisible();
        await uploadPdf(page, title);
        await documentList(page).getByRole('link', { name: new RegExp(title) }).click();
        await expect(page).toHaveURL(/\/documents\/[0-9a-f-]{36}$/);
        await expect(page.getByLabel('Title')).toHaveValue(title);
        await expect(page.getByText('In your inbox only you can see it.')).toBeVisible();

        // what the paper says: fields save when they lose focus
        await page.getByLabel('From').fill('Stadtwerke Musterstadt');
        await saved(page, () => page.getByLabel('From').press('Tab'));
        await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();
        await page.getByLabel('Date on the document').fill('2026-11-30');
        await saved(page, () => page.getByLabel('Date on the document').press('Enter'));
        await page.getByRole('textbox', { name: 'Add a tag' }).fill(tag);
        await saved(page, () => page.getByRole('textbox', { name: 'Add a tag' }).press('Enter'));
        await expect(page.getByRole('list', { name: 'Tags of this document' })).toContainText(tag);

        // file it
        await page.getByRole('combobox', { name: 'Collection' }).click();
        await saved(page, () => page.getByRole('option', { name: collection, exact: true }).click());
        await expect(page.getByRole('link', { name: collection, exact: true })).toBeVisible();

        await page.reload();
        await expect(page.getByLabel('From')).toHaveValue('Stadtwerke Musterstadt');
        await expect(page.getByLabel('Date on the document')).toHaveValue('2026-11-30');
        await expect(page.getByRole('combobox', { name: 'Collection' })).toHaveText(collection);

        // back in the collection: listed with its sender, date and tag
        await page.getByRole('link', { name: collection, exact: true }).click();
        const row = documentList(page).getByRole('link', { name: new RegExp(title) });
        await expect(row).toContainText('Stadtwerke Musterstadt');
        await expect(row).toContainText(tag);

        // found by its tag and by words, across everything
        await page.getByRole('link', { name: /All documents/ }).click();
        await expect(page.getByRole('heading', { name: 'All documents', level: 2 })).toBeVisible();
        await page.getByRole('list', { name: 'Tags' }).getByRole('link', { name: new RegExp(tag) }).click();
        await expect(documentList(page).getByRole('link')).toHaveCount(1);
        await expect(documentList(page).getByRole('link', { name: new RegExp(title) })).toBeVisible();
        await page.getByRole('link', { name: 'Clear the tag filter' }).click();
        // the page without the filter is rendered (not only its address changed) before anything is typed
        await expect(page.getByRole('link', { name: 'Clear the tag filter' })).toHaveCount(0);
        await page.getByRole('searchbox', { name: 'Search documents' }).fill('stadtwerke musterstadt');
        await expect(page).toHaveURL(/q=stadtwerke/);
        await expect(documentList(page).getByRole('link', { name: new RegExp(title) })).toBeVisible();
        await page.getByRole('searchbox', { name: 'Search documents' }).fill(uid('nothing'));
        await expect(page.getByText('Nothing matches')).toBeVisible();
    });

    test('a private collection is only for the people invited to it', async ({ page, memberPage }) => {
        const collection = uid('Contracts');
        const title = uid('Lease');
        const uuid = await createCollection(page, collection);
        await uploadPdf(page, title);
        await documentList(page).getByRole('link', { name: new RegExp(title) }).click();
        await expect(page).toHaveURL(/\/documents\/[0-9a-f-]{36}$/);
        const documentUrl = new URL(page.url()).pathname;

        // someone who is not invited: no collection, no document, no file
        await memberPage.goto(DOCUMENTS);
        await expect(memberPage.getByRole('heading', { name: 'Documents', level: 1 })).toBeVisible();
        await expect(memberPage.getByRole('link', { name: new RegExp(collection) })).toHaveCount(0);
        await expect(memberPage.getByRole('link', { name: new RegExp(title) })).toHaveCount(0);
        expect((await memberPage.request.get(documentUrl)).status()).toBe(404);
        expect((await memberPage.request.get(`${documentUrl}/file`)).status()).toBe(404);
        expect((await memberPage.request.get(`${DOCUMENTS}?in=${uuid}`)).status()).toBe(404);

        // the owner invites them as a reader
        await page.goto(`${DOCUMENTS}?in=${uuid}`);
        await page.getByRole('button', { name: 'Share', exact: true }).click();
        const people = page.getByRole('dialog', { name: `People in “${collection}”` });
        await people.getByRole('combobox', { name: 'Person to invite' }).click();
        await page.getByRole('option', { name: new RegExp(MEMBER) }).click();
        await people.getByRole('button', { name: 'Invite', exact: true }).click();
        await expect(people.getByRole('combobox', { name: `Role of ${MEMBER}` })).toHaveText('Can read');

        // now they read it, and change nothing
        await memberPage.goto(DOCUMENTS);
        await memberPage.getByRole('list', { name: 'Collections' }).getByRole('link', { name: new RegExp(collection) }).click();
        await expect(memberPage.getByRole('button', { name: 'Upload', exact: true })).toHaveCount(0);
        await documentList(memberPage).getByRole('link', { name: new RegExp(title) }).click();
        await expect(memberPage.getByLabel('Title')).toHaveValue(title);
        await expect(memberPage.getByLabel('Title')).toBeDisabled();
        await expect(memberPage.getByRole('button', { name: 'Delete', exact: true })).toHaveCount(0);
        const file = await memberPage.request.get(`${documentUrl}/file`);
        expect(file.status()).toBe(200);
        expect(file.headers()['content-type']).toContain('application/pdf');

        // deleting the collection takes its document along, after saying so
        await page.keyboard.press('Escape');
        await page.getByRole('button', { name: 'Collection: more' }).click();
        await page.getByRole('menuitem', { name: 'Delete collection' }).click();
        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toContainText('This also deletes the 1 document in it');
        await confirm.getByRole('button', { name: 'Delete collection and documents' }).click();
        await expect(page.getByRole('heading', { name: 'All documents', level: 2 })).toBeVisible();
        await expect(page.getByRole('link', { name: new RegExp(collection) })).toHaveCount(0);
        expect((await page.request.get(documentUrl)).status()).toBe(404);
    });

    test('scanned pages are saved as one PDF document', async ({ page }) => {
        const title = uid('Rental contract');
        await page.goto(`${DOCUMENTS}?in=inbox`);
        await page.getByRole('button', { name: 'Scan pages', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Scan pages' });
        await expect(dialog.getByRole('button', { name: 'Save scan' })).toBeDisabled();

        await dialog.getByTestId('scan-pictures').setInputFiles([
            { name: 'page-a.png', mimeType: 'image/png', buffer: PICTURE },
            { name: 'page-b.png', mimeType: 'image/png', buffer: PICTURE },
        ]);
        const pages = dialog.getByRole('list', { name: 'Scanned pages' }).getByRole('listitem');
        await expect(pages).toHaveCount(2);
        await dialog.getByTestId('scan-pictures').setInputFiles({ name: 'page-c.png', mimeType: 'image/png', buffer: PICTURE });
        await expect(pages).toHaveCount(3);
        await dialog.getByRole('button', { name: 'Remove page 3' }).click();
        await expect(pages).toHaveCount(2);

        await dialog.getByLabel('Title').fill(title);
        await dialog.getByRole('button', { name: 'Save 2 pages' }).click();

        await expect(page).toHaveURL(/\/documents\/[0-9a-f-]{36}$/);
        await expect(page.getByLabel('Title')).toHaveValue(title);
        await expect(page.getByText(`${title}.pdf`)).toBeVisible();
        await expect(page.getByText(/· 2 pages/)).toBeVisible();
        const file = await page.request.get(`${new URL(page.url()).pathname}/file`);
        expect(file.headers()['content-type']).toContain('application/pdf');
        expect((await file.body()).subarray(0, 8).toString()).toBe('%PDF-1.4');
    });
});
