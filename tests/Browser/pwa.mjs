import assert from 'node:assert/strict';
import { once } from 'node:events';
import { renameSync, symlinkSync } from 'node:fs';
import { connect, createServer } from 'node:net';
import { button, go, link, login, paths } from './actions.mjs';

// Offline emulation can leave service workers online. Cut the actual TCP
// connections, including keep-alive sockets, without changing the address.
export async function gateway(origin) {
    const sockets = new Set();
    let offline = false;
    const host = '127.0.0.1';
    const server = createServer((client) => {
        if (offline) return client.destroy();
        const app = connect({ host, port: new URL(origin).port });
        sockets.add(client);
        client.on('close', () => {
            sockets.delete(client);
            app.destroy();
        });
        client.on('error', () => app.destroy());
        app.on('error', () => client.destroy());
        client.pipe(app).pipe(client);
    });
    server.listen(0, host);
    await once(server, 'listening');
    return {
        origin: 'http://' + host + ':' + server.address().port,
        disconnect() {
            offline = true;
            for (const socket of sockets) socket.destroy();
        },
        restore() {
            offline = false;
        },
        close() {
            server.close();
            for (const socket of sockets) socket.destroy();
        },
    };
}

export default async function pwa(first, db, network) {
    await login(first, 'alex');
    await first.waitForFunction(() => navigator.serviceWorker.controller);
    const context = first.context();
    const second = await context.newPage();
    await go(second, paths['settings.profile.edit']);
    const draft = 'Saved after the other tab updated';
    const input = second.locator('#bio');
    await input.fill(draft);
    const loads = [0, 0];
    for (const [i, page] of [first, second].entries()) {
        assert.doesNotMatch(await page.title(), /Updated/);
        page.on('request', (req) => {
            if (req.isNavigationRequest()) loads[i]++;
        });
    }
    symlinkSync('update', '/versions/next');
    renameSync('/versions/next', '/versions/current');
    await first.evaluate(async () => {
        await (await navigator.serviceWorker.ready).update();
    });
    const update = (page) => button(page.locator('[data-sonner-toast]'), 'Reload');
    await update(first).waitFor();
    await update(second).waitFor();
    await update(first).click();
    await first.waitForFunction(() => document.title.includes('Updated'));
    await first.waitForLoadState('networkidle');
    assert.deepEqual(loads, [1, 0]);
    assert.equal(await input.inputValue(), draft);
    assert.ok(await input.evaluate((el) => document.activeElement === el));
    await second.locator('[data-save-bar] button').last().click();
    await second.waitForFunction(() => document.title.includes('Updated'));
    await second.waitForLoadState('networkidle');
    assert.equal(await input.inputValue(), draft);
    assert.deepEqual(loads, [1, 1]);
    assert.equal(db.prepare("select bio from users where username='alex'").get().bio, draft);
    network.disconnect();
    await first.goto(paths.dashboard);
    await first.getByRole('heading', { name: 'You’re offline' }).waitFor();
    network.restore();
    await link(first, 'Try again').click();
    await first.locator('#app main').first().waitFor();
    assert.match(await first.title(), /Dashboard/);
}
