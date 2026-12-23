import { expect, test, uid } from '../fixtures';

/*
 * Tools → one-time secret (v1.56.0): a password is generated and shared through a link that destroys itself.
 * The browser encrypts it (WebCrypto: the e2e app runs on 127.0.0.1, a secure context), the key is the part of
 * the link after "#", and the recipient opens it in another browser without an account.
 *
 * The journey only reads what a person sees. That the server stores ciphertext only, counts attempts and
 * answers every gone link alike is covered by tests/Feature/Tools; the encryption format by
 * tests/js/secrets-crypto.test.mjs.
 */

const SECRETS = '/tools/secrets';
const LINK = /\/s\/1-[A-Za-z0-9_-]{32}#[A-Za-z0-9_-]{43}$/;

test.describe('tools: one-time secret', () => {
    test('a generated password is shared with a passphrase, opened once by a guest, and gone afterwards', async ({ page, browser }) => {
        const label = uid('Database password');
        const passphrase = `correct horse ${uid('staple')}`;

        // Tools lists the tool; it needs no workspace in its address
        await page.goto('/tools');
        await expect(page.getByRole('heading', { name: 'Tools', level: 1 })).toBeVisible();
        await page.getByRole('list', { name: 'Tools' }).getByRole('link', { name: /One-time secret/ }).click();
        await expect(page).toHaveURL(/\/tools\/secrets$/);
        await expect(page.getByRole('heading', { name: 'One-time secret', level: 1 })).toBeVisible();

        // a generated password goes into the secret field
        const secretField = page.getByLabel('Secret', { exact: true });
        await page.getByRole('button', { name: 'Generate password' }).click();
        const generated = page.getByLabel('Generated password');
        await expect(generated).toHaveText(/^\S{20}$/);
        const offered = (await generated.textContent()) ?? '';
        await page.getByRole('button', { name: 'Another password' }).click();
        await expect(generated).not.toHaveText(offered);
        await page.getByRole('button', { name: 'Use this password' }).click();
        await expect(secretField).toHaveValue(/^\S{20}$/);
        const password = await secretField.inputValue();
        expect(password).not.toBe(offered);

        await page.getByLabel(/^Passphrase/).fill(passphrase);
        await page.getByLabel(/^Label/).fill(label);

        // only ciphertext leaves the browser: the request holds neither the password nor the passphrase
        const stored = page.waitForRequest((request) => request.method() === 'POST' && new URL(request.url()).pathname === SECRETS);
        await page.getByRole('button', { name: 'Create secret link' }).click();
        // (a browser that does not hand the multipart body to the test has nothing to look into)
        const body = (await stored).postData();
        if (body !== null) {
            expect(body).toContain('name="payload"');
            expect(body).not.toContain(password);
            expect(body).not.toContain(passphrase);
        }

        // the link exists only here and now: with its key after "#", a QR code, and the reminder
        await expect(page.getByRole('heading', { name: 'Your link is ready' })).toBeVisible();
        const link = await page.getByLabel('Secret link', { exact: true }).inputValue();
        expect(link).toMatch(LINK);
        if (body !== null) expect(body).not.toContain(link.split('#')[1]);
        await expect(page.getByRole('img', { name: 'QR code of the secret link' })).toBeVisible();
        await expect(page.getByText('Copy it now.')).toBeVisible();
        await expect(page.getByText('Needs your passphrase.')).toBeVisible();
        await expect(page.getByText('Can be opened: 1 time')).toBeVisible();

        const myLinks = page.getByRole('list', { name: 'My links' });
        const row = myLinks.getByRole('listitem').filter({ hasText: label });
        await expect(row).toContainText('Waiting');
        await expect(row.getByRole('button', { name: 'Delete now' })).toBeVisible();
        // the list never shows the link or the secret
        await expect(myLinks).not.toContainText(password);
        await expect(myLinks).not.toContainText('/s/1-');

        // ── the recipient: another browser, no session ──────────────────────────────────────
        const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
        const guest = await context.newPage();
        const errors: string[] = [];
        guest.on('pageerror', (error) => errors.push(error.message));

        // without the part after "#" there is no key: the page says so and offers nothing to click
        await guest.goto(link.split('#')[0]);
        await expect(guest.getByRole('heading', { name: 'Someone shared a secret with you' })).toBeVisible();
        await expect(guest.getByText('This link is incomplete')).toBeVisible();
        await expect(guest.getByRole('button', { name: 'Reveal the secret' })).toHaveCount(0);

        // the whole link in the same tab (only the part after "#" is new: no page load); looking again uses nothing up
        await guest.goto(link);
        await expect(guest.getByText('This link is incomplete')).toHaveCount(0);
        await guest.reload();
        await expect(guest.getByRole('heading', { name: 'Someone shared a secret with you' })).toBeVisible();
        await expect(guest.getByText('Can still be opened: 1 time')).toBeVisible();
        const reveal = guest.getByRole('button', { name: 'Reveal the secret' });
        await expect(reveal).toBeEnabled();

        // a wrong passphrase is counted and reveals nothing
        await guest.getByLabel('Passphrase', { exact: true }).fill('not the passphrase');
        await reveal.click();
        await expect(guest.getByRole('alert')).toContainText('Wrong passphrase. 4 more wrong attempts and the secret is destroyed.');
        await expect(guest.getByTestId('revealed-secret')).toHaveCount(0);

        // the right one: decrypted in this browser
        await guest.getByLabel('Passphrase', { exact: true }).fill(passphrase);
        await reveal.click();
        await expect(guest.getByRole('heading', { name: 'Here is the secret' })).toBeVisible();
        await expect(guest.getByTestId('revealed-secret')).toHaveValue(password);
        await expect(guest.getByRole('status')).toContainText('That was the last time this link could be opened.');
        // the key is taken out of the address and of the history entry once it has done its work
        await expect.poll(() => new URL(guest.url()).hash).toBe('');
        await expect.poll(() => guest.evaluate(() => JSON.stringify(window.history.state))).not.toContain(link.split('#')[1]);
        await expect(guest.getByTestId('revealed-secret')).toHaveValue(password);

        // a second visit: gone, with the one message every dead link gets
        await guest.goto(link);
        const again = await guest.reload();
        expect(again?.status()).toBe(404);
        await expect(guest.getByRole('heading', { name: 'This secret is no longer available' })).toBeVisible();
        await expect(guest.getByRole('button', { name: 'Reveal the secret' })).toHaveCount(0);
        expect(errors, 'uncaught errors on the recipient’s page').toEqual([]);
        await context.close();

        // ── back at the creator: used up, nothing left to delete ────────────────────────────
        await page.reload();
        const used = page.getByRole('list', { name: 'My links' }).getByRole('listitem').filter({ hasText: label });
        await expect(used).toContainText('Used up');
        await expect(used.getByRole('button', { name: 'Delete now' })).toHaveCount(0);
    });

    test('"Delete now" ends a link before anyone opened it', async ({ page, browser }) => {
        const label = uid('Wifi key');

        await page.goto(SECRETS);
        await page.getByLabel('Secret', { exact: true }).fill('hunter2-but-longer');
        await page.getByLabel(/^Label/).fill(label);
        await page.getByRole('button', { name: 'Create secret link' }).click();
        await expect(page.getByRole('heading', { name: 'Your link is ready' })).toBeVisible();
        const link = await page.getByLabel('Secret link', { exact: true }).inputValue();
        expect(link).toMatch(LINK);

        const row = page.getByRole('list', { name: 'My links' }).getByRole('listitem').filter({ hasText: label });
        await row.getByRole('button', { name: 'Delete now' }).click();
        const dialog = page.getByRole('alertdialog', { name: 'Delete this link now?' });
        await dialog.getByRole('button', { name: 'Delete now', exact: true }).click();
        await expect(row).toContainText('Deleted by you');
        await expect(row.getByRole('button', { name: 'Delete now' })).toHaveCount(0);
        // the dead link is no longer on show
        await expect(page.getByRole('heading', { name: 'Your link is ready' })).toHaveCount(0);

        const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
        const guest = await context.newPage();
        await guest.goto(link);
        await expect(guest.getByRole('heading', { name: 'This secret is no longer available' })).toBeVisible();
        await context.close();
    });
});
