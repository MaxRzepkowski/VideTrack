import assert from 'node:assert/strict';
import { button, delayReply, go, login, paths, saved } from './actions.mjs';

async function language(page, db, locale) {
    await page.locator('#locale').selectOption(locale);
    await page.locator('[data-save-bar] button').last().click();
    await page.waitForFunction((value) => document.documentElement.lang === value, locale);
    await page.reload({ waitUntil: 'networkidle' });
    assert.equal(await page.locator('#locale').inputValue(), locale);
    assert.equal(db.prepare("select locale from users where username='alex'").get().locale, locale);
}

export default async function recovery(page, db) {
    await login(page, 'alex');
    await go(page, paths['settings.profile.edit']);
    await language(page, db, 'pl');
    let deny = 'pl';
    await page.route('**/lang/*', (route) => {
        const path = new URL(route.request().url()).pathname;
        if (deny === 'both' || (deny === 'pl' && path.startsWith('/lang/pl.'))) return route.fulfill({ status: 503, body: 'Unavailable' });
        return route.continue();
    });
    await go(page, paths.dashboard);
    assert.equal(await page.locator('html').getAttribute('lang'), 'en');
    await page.getByRole('heading', { name: 'Dashboard' }).waitFor();
    deny = 'both';
    await page.reload({ waitUntil: 'commit' });
    const prompt = page.locator('[data-translation-error]');
    await prompt.waitFor();
    assert.equal(await page.locator('#app').innerHTML(), '');
    deny = null;
    await prompt.getByRole('button').click();
    await page.locator('#app main').first().waitFor();
    await page.waitForLoadState('networkidle');
    assert.equal(await page.locator('html').getAttribute('lang'), 'pl');
    await go(page, paths['settings.profile.edit']);
    await language(page, db, 'en');
    await go(page, paths['settings.integrations.index']);
    await page.clock.install();
    await button(page, 'Simkl').click();
    const client = page.getByRole('textbox', { name: 'Client ID of your Simkl app' });
    await client.fill('simkl-client');
    const polls = [];
    page.on('request', (req) => {
        if (new URL(req.url()).pathname === paths.poll) polls.push(req.url());
    });
    await saved(page, 'POST', paths.device, () =>
        delayReply(
            page,
            paths.device,
            () => button(page, 'Connect Simkl').click(),
            async () => {
                await button(page, 'Hardcover').click();
                await client.waitFor({ state: 'hidden' });
            },
        ),
    );
    await page.waitForLoadState('networkidle');
    await page.clock.fastForward(6000);
    await page.waitForLoadState('networkidle');
    assert.deepEqual(polls, []);
}
