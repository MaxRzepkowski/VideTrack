import assert from 'node:assert/strict';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { go, login, paths } from './actions.mjs';
import bundle from '/driver/lib/utilsBundle.js';

const pages = [
    'dashboard',
    'calendar',
    'statistics',
    'settings.profile.edit',
    'settings.preferences.edit',
    'settings.tracking.edit',
    'settings.channels.index',
    'settings.integrations.index',
    'ownerHistory',
    'lists',
    'notifications.index',
    'follows.index',
    'countdowns',
    'suggestions.index',
    'watchlist',
    'films',
];
const compare = existsSync('/reference');
const axe = readFileSync('/axe/axe.min.js', 'utf8');

function difference(file, actual) {
    if (!compare) return null;
    const expected = readFileSync('/reference/' + file);
    writeFileSync('/report/expected-' + file, expected);
    const { PNG } = bundle;
    const a = PNG.sync.read(actual);
    const b = PNG.sync.read(expected);
    const diff = new PNG({ width: Math.max(a.width, b.width), height: Math.max(a.height, b.height) });
    let changed = 0;
    for (let y = 0; y < diff.height; y++)
        for (let x = 0; x < diff.width; x++) {
            const offset = (y * diff.width + x) * 4;
            if (
                x >= a.width ||
                x >= b.width ||
                y >= a.height ||
                y >= b.height ||
                a.data.readUInt32BE((y * a.width + x) * 4) !== b.data.readUInt32BE((y * b.width + x) * 4)
            ) {
                changed++;
                diff.data.writeUInt32BE(0xff0055ff, offset);
            }
        }
    writeFileSync('/report/diff-' + file, PNG.sync.write(diff));
    return changed;
}

function overlap(oldWidth) {
    const logo = document.querySelector('header img[alt=VideTrack]');
    const search = [...document.querySelectorAll('header a')].find((a) => new URL(a.href).pathname === '/search' && a.clientWidth);
    if (!search) return null;
    if (oldWidth) logo.style.cssText = 'width:132px;max-width:none;flex-shrink:0;transition:none';
    return Math.max(0, logo.getBoundingClientRect().right - search.getBoundingClientRect().left);
}

async function audit() {
    const { violations, incomplete } = await window.axe.run(document, { runOnly: ['color-contrast', 'region'] });
    const details = (rules) =>
        rules.flatMap((rule) => rule.nodes.map((node) => ({ rule: rule.id, target: node.target, reason: node.failureSummary })));
    const overflow = [...document.querySelectorAll('main *')]
        .filter(
            (e) =>
                !e.childElementCount &&
                e.textContent.trim() &&
                e.clientWidth > 0 &&
                e.scrollWidth > e.clientWidth + 3 &&
                getComputedStyle(e).textOverflow !== 'ellipsis' &&
                !e.closest('.sr-only') &&
                e.getBoundingClientRect().right > innerWidth,
        )
        .map((e) => e.textContent.trim().slice(0, 60));
    return { width: document.documentElement.scrollWidth, overflow, violations: details(violations), incomplete: details(incomplete) };
}

// A horizontally scrolling nav can leave a label partly outside the viewport.
// Keep the original result, then recheck the same element in view.
async function recheck(items) {
    for (const item of items) {
        const element = document.querySelector(item.target[0]);
        if (!element || item.rule !== 'color-contrast') continue;
        element.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
        const result = await window.axe.run(element, { runOnly: ['color-contrast'] });
        item.afterScroll = result.violations.length ? 'violation' : result.incomplete.length || !result.passes.length ? 'review' : 'pass';
        if (item.afterScroll === 'review') {
            item.text = element.textContent.trim().slice(0, 60);
            item.color = getComputedStyle(element).color;
            for (let node = element; node; node = node.parentElement) {
                const style = getComputedStyle(node);
                if (style.backgroundImage !== 'none' || style.backgroundColor !== 'rgba(0, 0, 0, 0)') {
                    item.background = style.backgroundImage === 'none' ? style.backgroundColor : style.backgroundImage;
                    break;
                }
            }
        }
    }
    return items;
}

export default async function visual(page) {
    await page.clock.setFixedTime(new Date('2026-10-10T12:00:00Z'));
    await login(page, 'aleks');
    const results = [];
    if (!compare) console.log('No reference supplied. Capturing candidates only.');
    for (const viewport of [320, 390, 1280]) {
        await page.setViewportSize({ width: viewport, height: 850 });
        for (const [i, name] of pages.entries()) {
            const path = paths[name];
            const deferred = ['statistics', 'watchlist', 'films'].includes(name);
            await Promise.all([deferred ? page.waitForResponse((r) => r.headers()['x-inertia'] === 'true') : null, go(page, path)]);
            assert.equal(await page.locator('html').getAttribute('lang'), 'pl');
            await page.evaluate(() => document.fonts.ready);
            await page.evaluate(axe);
            const row = { name, viewport, overlap: await page.evaluate(overlap, false), ...(await page.evaluate(audit)) };
            if (['dashboard', 'settings.channels.index'].includes(name)) {
                const file = viewport + '-' + i + '.png';
                const actual = await page.screenshot({ path: '/report/' + file, fullPage: true, animations: 'disabled' });
                row.changedPixels = difference(file, actual);
            }
            row.incomplete = await page.evaluate(recheck, row.incomplete);
            if (viewport === 320 && name === 'dashboard') {
                row.oldOverlap = await page.evaluate(overlap, true);
                console.log('Logo overlap in pixels, current and fixed width', row.overlap, row.oldOverlap);
                assert.ok(row.oldOverlap > 0, 'Expected a collision with the old logo width');
            }
            results.push(row);
            writeFileSync('/report/results.json', JSON.stringify(results, null, 2));
        }
        console.log(viewport, results.length, 'pages checked');
    }
    assert.deepEqual(
        results
            .filter(
                (r) =>
                    r.width > r.viewport ||
                    r.overflow.length ||
                    r.violations.length ||
                    r.incomplete.some((item) => item.afterScroll === 'violation') ||
                    r.changedPixels ||
                    (r.viewport < 768 && r.overlap !== 0),
            )
            .map(({ name, viewport }) => [name, viewport]),
        [],
    );
    console.log(
        results.flatMap((row) => row.incomplete).filter((item) => item.afterScroll !== 'pass').length,
        'incomplete axe checks for manual review',
    );
}
