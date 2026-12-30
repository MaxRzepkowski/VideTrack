import assert from 'node:assert/strict';
import { button, delayReply, go, libraryWrite, link, login, paths, saved } from './actions.mjs';

async function account(page, db, user) {
    await saved(page, 'PATCH', paths['settings.timezone.detected'], () => login(page, user));
    const { zone } = db.prepare("select json_extract(preferences,'$.detected_timezone') zone from users where username=?").get(user);
    assert.equal(zone, 'Europe/Warsaw');
}

async function episodes(page, db) {
    await go(page, paths.search);
    await link(page, 'Game of Thrones').click();
    await link(page, 'Season 1').click();
    await page.waitForURL(paths.firstSeason);
    await link(page, 'Winter Is Coming').first().waitFor();
    const mark = 'Mark as watched';
    for (const [season, name] of [
        [1, 'Winter Is Coming'],
        [2, 'The North Remembers'],
    ]) {
        if (season === 2) await go(page, paths.secondSeason);
        await button(page, mark).nth(1).click();
        const dialog = page.getByRole('dialog', { name });
        const submit = button(dialog, mark);
        if (season === 1) {
            await button(dialog, 'Change the date').click();
            await page.getByRole('menuitem', { name: 'Specific date' }).click();
            const input = dialog.locator('input[type=datetime-local]');
            await input.fill('2026-03-29T02:30');
            assert.ok(await submit.isDisabled());
            await input.fill('2026-03-29T03:30');
        }
        await libraryWrite(page, 'POST', '/ui/v1/media/episode/1399:' + season + ':1/plays', () => submit.click());
        await dialog.waitFor({ state: 'hidden' });
    }
    const times = db.prepare('select plays.id,watched_at from plays join media_items on media_items.id=plays.media_item_id where title=?');
    assert.equal(times.get('Winter Is Coming').watched_at, '2026-03-29 01:30:00');
    await go(page, paths.dashboard);
    await page.getByRole('heading', { name: 'Up next to watch' }).waitFor();
    await page.getByText('The Kingsroad', { exact: false }).first().waitFor();
    assert.equal(
        db
            .prepare(
                "select title from library_entries join media_items on media_items.id=next_episode_id where media_item_id=(select id from media_items where title='Game of Thrones')",
            )
            .get().title,
        'The Kingsroad',
    );
    await go(page, paths.history);
    const recent = link(page, 'The North Remembers');
    await recent.waitFor();
    await link(page, 'Winter Is Coming').waitFor();
    await button(page, 'Remove this play: The North Remembers').click();
    await libraryWrite(page, 'DELETE', '/ui/v1/plays/' + times.get('The North Remembers').id, () =>
        button(page.getByRole('dialog'), 'Remove').click(),
    );
    await recent.waitFor({ state: 'hidden' });
    await page.reload({ waitUntil: 'networkidle' });
    await link(page, 'Winter Is Coming').waitFor();
    assert.equal(await recent.count(), 0);
    assert.equal(times.get('The North Remembers'), undefined);
}

async function edits(page, db, list) {
    await go(page, list);
    const patches = [];
    page.on('request', (r) => {
        if (r.method() === 'PATCH' && r.url().includes('/plays/')) patches.push(r.url());
    });
    const amounts = () =>
        db
            .prepare(
                "select plays.id,amount from plays join media_items on media_items.id=media_item_id where title in ('Cobalt','The Hobbit') order by plays.id",
            )
            .all();
    const [short, long, book] = amounts();
    const check = async (index, name, id, value, correct = false) => {
        const trigger = button(page.locator('main'), 'Change status').nth(index);
        await trigger.press('Enter');
        const dialog = page.getByRole('dialog', { name });
        await dialog.locator('[data-status-row=history]').press('Enter');
        const row = dialog.locator('[data-play-row="' + id + '"]');
        const edit = button(row, index ? 'Edit pages' : 'Edit hours');
        await edit.press('Enter');
        const input = row.getByRole('spinbutton');
        assert.equal(await input.inputValue(), value);
        assert.ok(await input.evaluate((el) => document.activeElement === el));
        if (correct) {
            await input.fill('2');
            await libraryWrite(page, 'PATCH', '/ui/v1/plays/' + id, () => input.press('Enter'));
        } else await input.press('Enter');
        await edit.waitFor();
        assert.ok(await edit.evaluate((el) => document.activeElement === el));
        await page.keyboard.press('Escape');
        await dialog.waitFor({ state: 'hidden' });
        assert.ok(await trigger.evaluate((el) => document.activeElement === el));
    };
    for (let pass = 0; pass < 2; pass++) {
        await check(0, 'Cobalt', short.id, '0');
        await check(0, 'Cobalt', long.id, '1.5');
        await check(1, 'The Hobbit', book.id, '400');
        assert.deepEqual(patches, []);
        assert.deepEqual(
            amounts().map((row) => row.amount),
            [2, 90, 400],
        );
        await page.reload({ waitUntil: 'networkidle' });
    }
    await check(0, 'Cobalt', short.id, '0', true);
    await page.reload({ waitUntil: 'networkidle' });
    await check(0, 'Cobalt', short.id, '2');
    assert.equal(patches.length, 1);
    assert.deepEqual(
        amounts().map((row) => row.amount),
        [120, 90, 400],
    );
}

async function lists(page, db, list) {
    await go(page, list);
    const manage = button(page, 'Manage lists').first();
    await manage.click();
    const picker = page.getByRole('dialog', { name: 'Add to lists' });
    await picker.getByRole('textbox').fill('Later');
    await libraryWrite(page, 'PUT', /\/game\/7346\/lists\/\d+$/, () =>
        delayReply(
            page,
            paths['ui.lists.store'],
            () => button(picker, 'Create').click(),
            async () => {
                if (await picker.isVisible()) await page.keyboard.press('Escape');
                await link(page, 'VideTrack').click();
                await page.waitForURL(paths.dashboard);
            },
        ),
    );
    await go(page, list);
    await manage.click();
    await picker.getByRole('button', { name: /Later/, pressed: true }).waitFor();
    await picker.getByRole('button', { name: /Favourites/, pressed: true }).waitFor();
    assert.deepEqual(
        db
            .prepare(
                "select lists.title from lists join list_items on lists.id=list_id join media_items on media_items.id=media_item_id where media_items.title='Cobalt' order by lists.title",
            )
            .all()
            .map((row) => row.title),
        ['Favourites', 'Later'],
    );
}

export default async function library(page, db) {
    await account(page, db, 'alex');
    const list = paths.favourites;
    await episodes(page, db);
    await edits(page, db, list);
    await lists(page, db, list);
    await page.keyboard.press('Escape');
    await button(page, 'Account').click();
    await page.getByRole('menuitem', { name: 'Sign out' }).click();
    await page.waitForURL(paths.login);
    await account(page, db, 'robin');
}
