import ReleasesSection from '@/components/media/ReleasesSection.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, screen } from '@/test/dom';
import { setPreferences } from '@/test/page';
import type { ReleaseEntry } from '@/types/media';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';

const release = (region: string, kind: ReleaseEntry['kind'], date: string, note: string | null = null): ReleaseEntry => ({
    region,
    kind,
    date,
    note,
});

let wrapper: VueWrapper | null = null;

// The dialog renders into the body, so each test takes its own away.
afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

function section(releases: ReleaseEntry[], releaseDate: string | null = null, offerRegions: string[] = []): VueWrapper {
    wrapper = mount(ReleasesSection, { props: { releases, releaseDate, offerRegions }, attachTo: document.body });

    return wrapper;
}

/** Opens the dialog from the tile whose caption is `label`; a tile with countries behind it is a button. */
async function openTile(page: VueWrapper, label: string): Promise<void> {
    const tile = page.findAll('button').find((button) => button.text().startsWith(label));

    if (tile === undefined) {
        throw new Error(`No "${label}" tile opens the dialog.`);
    }

    await tile.trigger('click');
    await flushPromises();
}

const dialogRows = () =>
    screen()
        .findAll('li')
        .map((row) => row.text());

describe('the tiles', () => {
    it('give each kind its earliest date worldwide, in the order they came', () => {
        const page = section([
            release('US', 'premiere', '2024-02-15', 'Berlinale'),
            release('DE', 'theatrical', '2024-02-29'),
            release('US', 'digital', '2024-04-16'),
            release('GB', 'disc', '2024-05-13'),
        ]);

        expect(page.text()).toMatch(/Premiere\s*February 15, 2024.*Digital\s*April 16, 2024.*Disc\s*May 13, 2024/);
        expect(page.text()).not.toContain('February 29, 2024');
    });

    it('put a streaming release first when it came before the cinemas', () => {
        const page = section([release('KZ', 'theatrical', '2025-09-03'), release('US', 'digital', '2025-09-02')]);

        expect(page.text()).toMatch(/Digital\s*September 2, 2025.*Premiere\s*September 3, 2025/);
    });

    it("let the film's own release date stand for a premiere nobody dated", () => {
        expect(section([], '2023-06-01').text()).toMatch(/Premiere\s*June 1, 2023/);
    });

    it('count down to a release still ahead, and not to one already behind', () => {
        const text = section([release('US', 'premiere', '2024-01-10'), release('US', 'digital', '2026-10-20')]).text();

        expect(text).toMatch(/Digital\s*October 20, 2026\s*next week/);
        expect(text).toMatch(/January 10, 2024\s*1 country/);
    });

    it("count a release with no hour in the viewer's own days, not to midnight in UTC", () => {
        // 21:00 on the 19th in Warsaw: five hours short of the 20th in UTC, the next day for the viewer.
        vi.setSystemTime(new Date('2026-10-19T19:00:00Z'));
        setPreferences({ timezone: 'Europe/Warsaw' });

        expect(section([release('US', 'digital', '2026-10-20')]).text()).toMatch(/October 20, 2026\s*tomorrow/);
    });

    it('say a film is out online where only the offers know it, naming where that comes from', () => {
        const page = section([release('US', 'theatrical', '2024-03-01')], null, ['US', 'GB']);

        expect(page.text()).toMatch(/Premiere\s*March 1, 2024.*Digital\s*Available\s*2 countries.*JustWatch/);
    });

    it('trust a dated digital release over the offers', () => {
        const page = section([release('US', 'digital', '2024-04-16')], null, ['US', 'GB']);

        expect(page.text()).toMatch(/Digital\s*April 16, 2024/);
        expect(page.text()).not.toContain('JustWatch');
    });

    it('leave the section out when nothing is dated', () => {
        expect(section([]).find('section').exists()).toBe(false);
    });
});

describe('the dialog', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const page = section([
            release('DE', 'premiere', '2024-02-15', 'Berlinale'),
            release('US', 'limited', '2024-02-23'),
            release('US', 'theatrical', '2024-03-01'),
            release('GB', 'theatrical', '2024-03-01'),
            release('PL', 'theatrical', '2024-03-08'),
            release('JP', 'theatrical', '2024-04-12', 'IMAX'),
            release('US', 'digital', '2024-04-16'),
            release('GB', 'digital', '2024-04-22'),
            release('US', 'disc', '2024-05-14', '4K Blu-ray'),
            release('US', 'tv', '2026-01-01'),
        ]);

        await expectAccessible(page);

        await openTile(page, 'Premiere');

        await expectAccessible(screen().get('[role="dialog"]'));
    });

    it('opens on the tile it was opened from', async () => {
        const page = section([release('US', 'premiere', '2024-02-15'), release('GB', 'digital', '2024-04-16')]);

        await openTile(page, 'Digital');

        expect(dialogRows()).toEqual([expect.stringMatching(/^United Kingdom.*April 16, 2024$/)]);
    });

    it('names the type of each cinema release and the note beside it', async () => {
        const page = section([release('US', 'premiere', '2024-02-15', 'Berlinale'), release('DE', 'theatrical', '2024-02-29')]);

        await openTile(page, 'Premiere');

        expect(dialogRows()).toEqual([
            expect.stringMatching(/^United States.*Premiere.*Berlinale.*February 15, 2024$/),
            expect.stringMatching(/^Germany.*Theatrical.*February 29, 2024$/),
        ]);
    });

    it('keeps television out of the tiles, and in the dialog for whoever looks', async () => {
        const page = section([release('US', 'premiere', '2024-02-15'), release('US', 'tv', '2026-01-01')]);

        expect(page.text()).not.toContain('TV');

        await openTile(page, 'Premiere');
        await buttonNamed(screen(), 'TV (1)').trigger('click');

        expect(dialogRows()).toEqual([expect.stringMatching(/^United States.*January 1, 2026$/)]);
    });

    it('lists the countries with an offer, without dates it does not have', async () => {
        const page = section([release('US', 'theatrical', '2024-03-01')], null, ['GB']);

        await openTile(page, 'Digital');

        expect(dialogRows()).toEqual([expect.stringMatching(/^United Kingdom.*N\/A$/)]);
    });
});
