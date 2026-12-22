import { expect, test, uid } from '../fixtures';
import { REMOTE, SEED } from '../env';
import { projectWithIssue } from '../helpers/time-overview';

/** Two different 1×1 PNGs (red, blue). */
const RED = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', 'base64');
const BLUE = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgYPgPAAEDAQAIicLsAAAAAElFTkSuQmCC', 'base64');

/**
 * Replacing a custom project icon (GitHub #154): every upload gets its own file name, so the URL
 * changes (the settings form sees a change, browsers / CDNs don't keep the old image) and the
 * superseded file is gone.
 */
test.describe('project icon', () => {
    test('uploading a second icon gives a new URL and removes the old file', async ({ page }) => {
        if (REMOTE) test.setTimeout(240_000); // room for the wait on the server's file cache below
        const project = await projectWithIssue(page, uid('Icon issue'));
        const upload = async (name: string, buffer: Buffer): Promise<string> => {
            const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '';
            const response = await page.request.post(`/workspaces/${SEED.workspace}/projects/${project.slug}/icon`, {
                headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf), Accept: 'application/json' },
                multipart: { icon: { name, mimeType: 'image/png', buffer } },
            });
            expect(response.status(), await response.text()).toBe(200);
            return (await response.json()).icon_display as string;
        };

        const first = await upload('red.png', RED);
        expect((await page.request.get(first)).status()).toBe(200);

        const second = await upload('blue.png', BLUE);
        expect(second).not.toBe(first);
        const served = await page.request.get(second);
        expect(served.status()).toBe(200);
        expect(Buffer.from(await served.body()).equals(BLUE)).toBe(true);
        // The superseded file is gone (403/404 by server). nginx may keep answering from its open-file
        // cache for a while after the delete (dev.brainitive.app did: same ETag, 200), so on a real
        // server the journey waits for it.
        await expect.poll(async () => (await page.request.get(first)).status(), { timeout: REMOTE ? 150_000 : 5_000, intervals: [500, 2_000, 5_000] }).toBeGreaterThanOrEqual(400);

        // the settings page shows the new icon
        await page.goto(`/workspaces/${SEED.workspace}/projects/${project.slug}/edit`);
        await expect(page.locator(`img[src$="${new URL(second, page.url()).pathname}"]`).first()).toBeVisible();
    });
});
