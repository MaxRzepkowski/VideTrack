import Calendar from '@/pages/Calendar.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import { setPageProps } from '@/test/page';
import { appLayoutStub, linkStub } from '@/test/stubs';
import type { CalendarMonth } from '@/types/media';
import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const month = { month: '2026-10-01', start: '2026-09-28', end: '2026-11-01', days: [] };

let visits: string[] = [];

beforeEach(() => {
    visits = [];
    vi.spyOn(router, 'get').mockImplementation(((url: string) => visits.push(url)) as never);
    setPageProps({});
});

function dateField() {
    return mount(Calendar, {
        props: {
            anchor: '2026-10-01',
            today: '2026-10-10',
            prev: '2026-09-01',
            next: '2026-11-01',
            month,
            feedUrl: '/feed',
            rssUrl: '/rss',
        },
        global: {
            stubs: { AppLayout: appLayoutStub, MonthGrid: true, Head: true, Link: true },
        },
    }).find('input[type="date"]');
}

describe('the date jump', () => {
    // The jump waits for the typing to settle: the test moves that wait on.
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('waits for the typing to settle, then goes to the date it settled on', async () => {
        const field = dateField();

        for (const value of ['0002-10-01', '0020-10-01', '0202-10-01', '2027-10-01']) {
            await field.setValue(value);
        }

        expect(visits).toEqual([]);

        vi.advanceTimersByTime(700);
        expect(visits).toEqual(['/calendar/2027-10-01']);
    });

    it('goes at once on Enter, and only once', async () => {
        const field = dateField();

        await field.setValue('2027-03-01');
        await field.trigger('keydown', { key: 'Enter' });
        await field.trigger('blur');
        vi.advanceTimersByTime(700);

        expect(visits).toEqual(['/calendar/2027-03-01']);
    });
});

describe('the calendar page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        useMediaTypes();
        const full: CalendarMonth = {
            ...month,
            days: [
                {
                    date: '2026-10-14',
                    entries: [
                        { media: mediaSummary({ type: 'movie', ref: '603', title: 'Premiere', posterPath: '/poster.jpg' }), showTitle: null },
                        {
                            media: mediaSummary({ type: 'episode', ref: '95396:2:5', title: 'The Return', number: 5, extra: { seasonNumber: 2 } }),
                            showTitle: 'Severance',
                        },
                    ],
                    events: [
                        {
                            event: {
                                provider: 'igdb',
                                ref: '7',
                                name: 'Showcase',
                                startsAt: '2026-10-14T18:00:00Z',
                                endsAt: '2026-10-14T20:00:00Z',
                                liveStreamUrl: null,
                                logoPath: null,
                            },
                            mediumType: 'game',
                        },
                    ],
                },
            ],
        };
        const wrapper = mount(Calendar, {
            props: {
                anchor: '2026-10-01',
                today: '2026-10-10',
                prev: '2026-09-01',
                next: '2026-11-01',
                month: full,
                feedUrl: '/feed',
                rssUrl: '/rss',
            },
            global: { stubs: { AppLayout: appLayoutStub, Head: true, Link: linkStub } },
        });

        await expectAccessible(wrapper);
    });
});
