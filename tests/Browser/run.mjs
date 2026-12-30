import assert from 'node:assert/strict';
import { DatabaseSync } from 'node:sqlite';
import { paths } from './actions.mjs';
import { catalog } from './catalog.mjs';
import { gateway } from './pwa.mjs';
import playwright from '/driver/index.js';

const app = process.env.APP_URL;
const errors = [];
const api = catalog(errors);
const db = new DatabaseSync('/data/library.sqlite', { readOnly: true });
const browser = await playwright[process.env.ENGINE].launch();
console.log(process.env.ENGINE, browser.version());
try {
    for (const suite of ['library', 'recovery', 'visual', 'pwa']) {
        if (!['all', suite].includes(process.env.E2E_SUITE ?? 'all')) continue;
        console.time(suite);
        const network = suite === 'pwa' ? await gateway(app) : null;
        const origin = network?.origin ?? app;
        const context = await browser.newContext({
            baseURL: origin,
            locale: suite === 'visual' ? 'pl-PL' : 'en-US',
            timezoneId: 'Europe/Warsaw',
            reducedMotion: 'reduce',
            serviceWorkers: suite === 'pwa' ? 'allow' : 'block',
        });
        context.setDefaultTimeout(12000);
        if (suite !== 'pwa')
            await context.addInitScript(() => {
                delete Navigator.prototype.serviceWorker;
            });
        context.on('weberror', (e) => errors.push(e.error().message));
        context.on('request', (req) => {
            const url = new URL(req.url());
            if (url.origin !== origin) errors.push('External request ' + url.hostname);
        });
        context.on('response', (res) => {
            const path = new URL(res.url()).pathname;
            if (res.status() < 400) return;
            if (suite === 'recovery' && path.startsWith('/lang/') && res.status() === 503) return;
            if (suite === 'pwa' && path === paths['settings.profile.edit'] && res.status() === 409) return;
            errors.push(res.status() + ' ' + path);
        });
        try {
            const { default: run } = await import('./' + suite + '.mjs');
            await run(await context.newPage(), db, network);
            assert.deepEqual(errors, []);
            console.timeEnd(suite);
        } catch (error) {
            console.error(errors);
            for (const [i, page] of context.pages().entries()) {
                console.error(
                    await page.title(),
                    page.url(),
                    (
                        await page
                            .locator('body')
                            .ariaSnapshot({ timeout: 2000 })
                            .catch(() => '')
                    ).slice(-1650),
                );
                await page.screenshot({ path: '/report/' + suite + '-' + i + '.png', timeout: 3000 }).catch(() => {});
            }
            throw error;
        } finally {
            network?.close();
            await context.close();
        }
    }
} finally {
    await browser.close();
    api.close();
    db.close();
}
