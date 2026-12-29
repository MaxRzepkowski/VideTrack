import ErrorBanner from '@/components/ErrorBanner.vue';
import Dashboard from '@/pages/Dashboard.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mediaSummary, upNextEntry, useMediaTypes, userState } from '@/test/factories';
import { setPageProps } from '@/test/page';
import { appLayoutStub } from '@/test/stubs';
import { mount, shallowMount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

function page(attention: number) {
    return shallowMount(Dashboard, {
        props: { stats: {}, upNext: [], playing: [], calendar: [], calendarSlots: 5, attention },
        global: { renderStubDefaultSlot: true },
    });
}

describe('Dashboard', () => {
    it('tells the admin how much of the instance needs them, and where to see it', () => {
        const banner = page(2).findComponent(ErrorBanner);

        expect(banner.props('message')).toBe('2 issues need your attention.');
        expect(banner.props('link')).toEqual({ href: '/settings.instance.index', label: 'Show details' });
    });

    it('says nothing when nothing needs anyone', () => {
        expect(page(0).findComponent(ErrorBanner).exists()).toBe(false);
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        useMediaTypes();
        const stat = { amount: 600, watched: 4, plays: 5, titles: 3, estimatedMinutes: null };
        const wrapper = mount(Dashboard, {
            props: {
                stats: { movie: stat, show: stat, game: stat, book: { ...stat, estimatedMinutes: 600 } },
                upNext: [
                    upNextEntry(),
                    upNextEntry({ show: mediaSummary({ type: 'show', ref: '1396', title: 'Breaking Bad', posterPath: '/bb.jpg' }) }),
                ],
                playing: [
                    {
                        media: mediaSummary({ type: 'game', ref: 'g1', title: 'Hades', year: 2020, posterPath: '/hades.jpg' }),
                        progress: 90,
                        nextPart: null,
                        remainingShare: null,
                        at: null,
                    },
                    {
                        media: mediaSummary({ type: 'book', ref: 'b1', title: 'Dune', progressTotal: 400 }),
                        progress: 100,
                        nextPart: null,
                        remainingShare: 0.75,
                        at: null,
                    },
                ],
                calendar: [
                    {
                        date: '2026-10-12',
                        entries: [
                            { media: mediaSummary({ type: 'movie', ref: '603', title: 'Premiere', posterPath: '/premiere.jpg' }), showTitle: null },
                        ],
                        events: [],
                    },
                ],
                calendarSlots: 5,
                attention: 2,
            },
            global: { stubs: { AppLayout: appLayoutStub, Head: true } },
        });

        await expectAccessible(wrapper);
    });

    it('keeps the reading shelf up for its last book finished there, as a card to rate it', async () => {
        useMediaTypes();
        const dune = mediaSummary({ type: 'book', ref: 'b1', title: 'Dune', progressTotal: 400 });
        setPageProps({ userStates: { 'book:b1': userState({ status: 'in_progress', progress: 390 }) } });
        const wrapper = mount(Dashboard, {
            props: {
                stats: {},
                upNext: [],
                playing: [{ media: dune, progress: 390, nextPart: null, remainingShare: 0.025, at: null }],
                calendar: [],
                calendarSlots: 5,
                attention: 0,
            },
            global: { stubs: { AppLayout: appLayoutStub, Head: true, MediaActionBar: true, CardBusyOverlay: true } },
        });

        setPageProps({ userStates: { 'book:b1': userState({ watched: true, plays: 1 }) } });
        await wrapper.setProps({ playing: [] });

        expect(wrapper.text()).toContain('Currently reading');
        expect(wrapper.text()).toContain('Rate this title');
        expect(wrapper.text()).toContain('Page 400 of 400');
    });
});
