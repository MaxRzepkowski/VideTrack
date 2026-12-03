import Overview from '@/pages/settings/instance/Overview.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { settingsPageStubs } from '@/test/stubs';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

type Props = InstanceType<typeof Overview>['$props'];

function page(props: Pick<Props, 'attention' | 'checkedAt'> & Partial<Props>) {
    return mount(Overview, {
        props: { sinceLastWeek: [], ...props },
        global: {
            stubs: { ...settingsPageStubs },
        },
    });
}

describe('Overview', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const wrapper = page({
            attention: [
                {
                    level: 'problem',
                    title: 'The scheduler is not running',
                    details: [
                        { text: 'Nothing refreshes and no notifications or digests go out.', moments: {} },
                        { text: 'Restart the container.', moments: {} },
                    ],
                    since: '2026-10-10T11:00:00+00:00',
                    link: null,
                },
                {
                    level: 'warning',
                    title: 'TMDB refuses the key',
                    details: [{ text: 'Answered 401 at :time.', moments: { time: '2026-10-08T10:30:00Z' } }],
                    since: '2026-10-08T10:30:00+00:00',
                    link: null,
                },
            ],
            checkedAt: '2026-10-10T11:52:00+00:00',
        });

        await expectAccessible(wrapper);
    });

    it('lists what needs the admin, with what to do', () => {
        const text = page({
            attention: [
                {
                    level: 'problem',
                    title: 'The scheduler is not running',
                    details: [
                        { text: 'Nothing refreshes and no notifications or digests go out.', moments: {} },
                        { text: 'Restart the container.', moments: {} },
                    ],
                    since: '2026-10-10T11:00:00+00:00',
                    link: null,
                },
            ],
            checkedAt: null,
        }).text();

        expect(text).toContain('The scheduler is not running');
        expect(text).toContain('Nothing refreshes and no notifications or digests go out. Restart the container.');
        expect(text).toContain('since 11:00 AM');
    });

    it('writes a moment in a detail and since when of another day with its date', () => {
        const text = page({
            attention: [
                {
                    level: 'warning',
                    title: 'TMDB refuses the key',
                    details: [{ text: 'Answered 401 at :time.', moments: { time: '2026-10-08T10:30:00Z' } }],
                    since: '2026-10-08T10:30:00+00:00',
                    link: null,
                },
            ],
            checkedAt: null,
        }).text();

        expect(text).toContain('Answered 401 at Oct 8, 2026, 10:30 AM.');
        expect(text).toContain('since Oct 8, 2026, 10:30 AM');
    });

    it('reads an empty list as checked when the checks have looked', () => {
        expect(page({ attention: [], checkedAt: '2026-10-10T11:52:00+00:00' }).text()).toContain('Everything works, checked');
        expect(page({ attention: [], checkedAt: null }).text()).toContain('Nothing needs your attention.');
    });

    it('tells what changed since a week before, a value without a week-old one standing alone', () => {
        const wrapper = page({
            attention: [],
            checkedAt: null,
            sinceLastWeek: [
                {
                    title: 'Database and disk',
                    rows: [
                        { label: 'Database', unit: 'bytes', value: 120 * 1024 * 1024, change: 12 * 1024 * 1024 },
                        { label: 'Free disk space', unit: 'bytes', value: 32154 * 1024 * 1024, change: null },
                    ],
                },
            ],
        });

        expect(wrapper.text()).toContain('Since last week');
        expect(wrapper.findAll('dt').map((term) => term.text())).toEqual(['Database', 'Free disk space']);
        expect(
            wrapper.findAll('dd').map((value) =>
                value
                    .findAll('span')
                    .map((part) => part.text())
                    .filter((part) => part !== ''),
            ),
        ).toEqual([['120 MB', '+12 MB'], ['32,154 MB']]);
    });

    it('leaves the weekly part out until something is measured', () => {
        expect(page({ attention: [], checkedAt: null }).text()).not.toContain('Since last week');
    });

    it('links the page an item names, in the words the item gives', () => {
        const release = 'https://github.com/example/videtrack/releases/tag/v0.7.0';
        const wrapper = page({
            attention: [
                { level: 'warning', title: 'Version 0.7.0 is available', details: [], since: null, link: { label: 'What’s new', url: release } },
            ],
            checkedAt: null,
        });

        expect(wrapper.text()).toContain('Version 0.7.0 is available');
        expect(wrapper.find(`a[href="${release}"]`).text()).toBe('What’s new');
    });

    it('marks the tab it is on', () => {
        const current = page({ attention: [], checkedAt: null }).find('[aria-current="page"]');

        expect(current.text()).toBe('Overview');
    });
});
