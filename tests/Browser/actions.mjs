import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

export const paths = JSON.parse(readFileSync('/data/routes.json', 'utf8'));

export const button = (within, name) => within.getByRole('button', { name, exact: true });
export const link = (within, name) => within.getByRole('link', { name, exact: true });

export async function go(page, path) {
    await page.goto(path, { waitUntil: 'networkidle' });
    await page.locator('#app main').first().waitFor();
}

export async function login(page, user) {
    await page.goto(paths.dashboard);
    await page.locator('#login').fill(user);
    await page.locator('#password').fill('password');
    await page.locator('button[type=submit]').click();
    await page.waitForURL(paths.dashboard, { waitUntil: 'networkidle' });
    await page.locator('#app main').first().waitFor();
}

export async function saved(page, method, path, click) {
    const [res] = await Promise.all([
        page.waitForResponse((r) => {
            const url = new URL(r.url()).pathname;
            return r.request().method() === method && (path instanceof RegExp ? path.test(url) : path === url);
        }),
        click(),
    ]);
    assert.ok(res.ok(), res.status() + ' ' + res.url());
}

// The write can finish before the page receives its new library state.
export async function libraryWrite(page, method, path, click) {
    const [props] = await Promise.all([
        page.waitForResponse((r) => r.request().headers()['x-inertia-partial-data']?.includes('userStates')),
        saved(page, method, path, click),
    ]);
    assert.ok(props.ok());
    await props.finished();
}

// Keep the browser's request, cookies and CSRF handling intact. Only the
// caller waits for the response, so another Inertia visit can finish first.
export async function delayReply(page, path, submit, whilePending) {
    await page.evaluate((path) => {
        const original = window.fetch;
        const gate = Promise.withResolvers();
        window.fetch = async (...args) => {
            const response = await original(...args);
            if (new URL(response.url).pathname === path && args[1]?.method === 'POST') {
                window.fetch = original;
                window.releaseReply = gate.resolve;
                await gate.promise;
            }
            return response;
        };
    }, path);
    await submit();
    await page.waitForFunction(() => !!window.releaseReply);
    try {
        await whilePending();
    } finally {
        await page.evaluate(() => window.releaseReply());
    }
}
