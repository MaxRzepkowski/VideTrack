import CountdownCard from '@/components/countdown/CountdownCard.vue';
import { mediaSummary, useMediaTypes, userPreferences } from '@/test/factories';
import { setPageProps, setPreferences } from '@/test/page';
import type { CountdownEntry } from '@/types/generated';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const Link = { props: ['href'], template: '<a :href="href"><slot /></a>' };

function card(media: Partial<CountdownEntry['media']>) {
    return mount(CountdownCard, {
        props: { entry: { media: mediaSummary({ type: 'game', ref: '7', title: 'The Witcher IV', ...media }), showTitle: null, filterType: 'game' } },
        global: { stubs: { Link } },
    });
}

beforeEach(() => {
    useMediaTypes();
    setPageProps({ auth: { user: { id: 1, name: 'Alex', username: 'alex', preferences: userPreferences() } } });
});

describe('CountdownCard', () => {
    it('counts down to an issue under its series with the printed number', () => {
        const media = mediaSummary({
            type: 'issue',
            ref: '10:51',
            number: 24,
            title: 'Return',
            releaseDate: '2026-10-20',
            extra: { issueNumber: '500A' },
        });
        const wrapper = mount(CountdownCard, {
            props: { entry: { media, showTitle: 'The Signal', filterType: 'comic' } },
            global: { stubs: { Link } },
        });

        expect(wrapper.text()).toMatch(/The Signal.*#500A.*Return/);
        expect(wrapper.find('a').attributes('href')).toBe('/issue.details/10/51');
    });

    it('ticks down to an exact day', () => {
        const wrapper = card({ releaseDate: '2026-10-20' });

        expect(wrapper.text()).toContain('9');
        expect(wrapper.text()).toContain('Releases October 20, 2026');
        expect(wrapper.text()).not.toContain('Out now');
    });

    it("counts a day with no hour to the start of the viewer's day, not to midnight in UTC", () => {
        // 16:00 on the 5th in Los Angeles is midnight of the 6th in UTC: hours to go for the viewer.
        vi.setSystemTime(new Date('2026-12-06T00:00:00Z'));
        setPreferences({ timezone: 'America/Los_Angeles' });
        expect(card({ releaseDate: '2026-12-06' }).text()).not.toContain('Out now');

        // 00:30 on the 6th in Warsaw is still the 5th in UTC: the day has come for the viewer.
        vi.setSystemTime(new Date('2026-12-05T23:30:00Z'));
        setPreferences({ timezone: 'Europe/Warsaw' });
        expect(card({ releaseDate: '2026-12-06' }).text()).toContain('Out now');
    });

    it("dates a broadcast slot on the viewer's day of it", () => {
        // Monday 21:00 in New York is Tuesday in Warsaw.
        setPreferences({ timezone: 'Europe/Warsaw' });
        expect(card({ releaseDate: '2026-10-19', releaseTime: '2026-10-20T01:00:00Z' }).text()).toContain('Releases October 20, 2026');

        setPreferences({ timezone: 'America/New_York' });
        expect(card({ releaseDate: '2026-10-19', releaseTime: '2026-10-20T01:00:00Z' }).text()).toContain('Releases October 19, 2026');
    });

    it('names a year or a quarter instead of counting down to the day that stands in for it', () => {
        const year = card({ releaseDate: '2028-12-31', extra: { releasePrecision: 'year' } });

        expect(year.text()).toContain('Releases 2028');
        expect(year.text()).not.toContain('December 31');
        expect(year.findAll('.tabular-nums')).toHaveLength(0);

        // A stand-in day already behind it is not "out": the quarter may still be running.
        const quarter = card({ releaseDate: '2026-10-01', extra: { releasePrecision: 'quarter' } });

        expect(quarter.text()).toContain('Q4 2026');
        expect(quarter.text()).not.toContain('Out now');
    });
});
