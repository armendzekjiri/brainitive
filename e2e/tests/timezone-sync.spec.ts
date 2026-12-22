import { expect, test } from '../fixtures';

/* Chrome still reports old zone names such as "Asia/Calcutta". Systems without tzdata-legacy
   (Debian/Ubuntu) don't know them, so the server saves the current name ("Asia/Kolkata") — and
   the browser doesn't send its old name again on every page load (v1.54.0). */
test.describe('time zone sync', () => {
    // Firefox cannot be started with the old name at all ("Invalid timezone ID: Asia/Calcutta"),
    // so the journey died before its first step in every nightly Firefox run
    test.skip(({ browserName }) => browserName === 'firefox', 'Firefox refuses the legacy zone name this journey is about');
    test.use({ timezoneId: 'Asia/Calcutta' });

    test('an old zone name is saved under its current name, once', async ({ page }) => {
        await page.goto('/profile');

        // what the browser sends on its own, and the old name sent explicitly
        const status = await page.evaluate(async () => (await (window as unknown as { axios: { patch: (url: string, data: object) => Promise<{ status: number }> } }).axios.patch('/profile/preferences', { timezone: 'Asia/Calcutta' })).status);
        expect(status).toBe(204);

        await page.reload();
        await expect(page.getByText('Times use your time zone: Asia/Kolkata')).toBeVisible();

        const sent: string[] = [];
        page.on('request', (r) => {
            if (r.method() === 'PATCH' && r.url().endsWith('/profile/preferences')) sent.push(r.url());
        });
        await page.reload();
        await expect(page.getByText('Times use your time zone: Asia/Kolkata')).toBeVisible();
        await page.waitForLoadState('networkidle');
        expect(sent, 'the zone is not sent again after it was saved').toEqual([]);
    });
});
