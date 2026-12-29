import ConfirmDialog from '@/components/ConfirmDialog.vue';
import MediaActionBar from '@/components/media/MediaActionBar.vue';
import MediaStatusPanel from '@/components/media/MediaStatusPanel.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import WatchNextPanel from '@/components/media/WatchNextPanel.vue';
import WatchedModal from '@/components/media/WatchedModal.vue';
import { useMediaActions } from '@/composables/useMediaActions';
import { useMediaModals } from '@/composables/useMediaModals';
import ComicDetails from '@/pages/media/ComicDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, screen } from '@/test/dom';
import { episodePointer, mediaDetails, mediaSummary, useMediaTypes, userState, type MediaDetailsFields } from '@/test/factories';
import { answerWith, sent } from '@/test/http';
import { reloadProps, setPageProps } from '@/test/page';
import { titlePageStubs } from '@/test/stubs';
import type { ComicExtra } from '@/types/extras';
import type { MediaDetails } from '@/types/media';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

beforeEach(() => useMediaTypes());

const comic = (fields: MediaDetailsFields<ComicExtra> = {}): MediaDetails<ComicExtra> =>
    mediaDetails<ComicExtra>({ type: 'comic', ref: '4050-18166', provider: 'comicvine', title: 'Saga', year: 2012, ...fields });

function page(details: MediaDetails<ComicExtra>) {
    return shallowMount(ComicDetails, {
        props: { comic: details },
        global: { stubs: titlePageStubs },
    });
}

describe('ComicDetails', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const details = comic({
            posterPath: '/saga.jpg',
            releaseDate: '2012-03-14',
            overview: 'Two soldiers from opposite sides of a galactic war fall in love.',
            genres: ['Science fiction'],
            extra: { publisher: 'Image', issues: 66, creators: ['Brian K. Vaughan', 'Fiona Staples'] },
        });
        const otherMedia = [
            { relation: 'adaptation' as const, label: null, media: mediaSummary({ type: 'show', ref: '1', title: 'Saga', year: 2027 }) },
        ];
        const recentlyViewed = [mediaSummary({ type: 'comic', ref: '4050-1', provider: 'comicvine', title: 'Paper Girls', year: 2015 })];

        const wrapper = mount(ComicDetails, { props: { comic: details, otherMedia, recentlyViewed }, global: { stubs: titlePageStubs } });

        await expectAccessible(wrapper);
    });

    it('chips the publisher and how many issues the volume runs to', () => {
        const chips = page(comic({ extra: { publisher: 'Image', issues: 66 } }))
            .findComponent(MediaTitleHeader)
            .props('chips');

        expect(chips).toEqual(['Image', '66 issues']);
    });

    it('chips nothing the provider did not say', () => {
        expect(page(comic()).findComponent(MediaTitleHeader).props('chips')).toEqual([]);
    });

    it('names its creators under the overview and among the details, with the year of the first issue', () => {
        const wrapper = page(comic({ extra: { creators: ['Brian K. Vaughan', 'Fiona Staples'] } }));
        const people = wrapper.findComponent(OverviewSection).props('people') ?? [];
        const rows = wrapper.findComponent(MediaTitleHeader).props('detailRows');

        expect(people.map(({ name, roles }) => [name, roles])).toEqual([
            ['Brian K. Vaughan', ['Creator']],
            ['Fiona Staples', ['Creator']],
        ]);
        expect(rows.map((row) => [row.label, row.value])).toEqual([
            ['First issue year', '2012'],
            ['Publisher', null],
            ['Creators', 'Brian K. Vaughan, Fiona Staples'],
            ['Issues', null],
        ]);
    });
});

it('clears all displayed marks and restarts the count at four distinct issues without remounting', async () => {
    vi.useFakeTimers({ now: new Date('2026-10-10T12:00:00Z'), toFake: ['Date', 'setTimeout', 'clearTimeout'] });
    const series = comic({ ref: '1', progressTotal: 716 });
    const issues = ['0', '1', '500', '500A'].map((number, index) =>
        mediaSummary({ type: 'issue', ref: '1:' + (index + 10), number: index + 1, extra: { issueNumber: number } }),
    );
    const childKeys = issues.map((issue) => 'issue:' + issue.ref);
    const nextEpisode = episodePointer({ type: 'issue', ref: '1:15', issueNumber: '501', number: 5, seasonNumber: null });
    const root = (count: number) =>
        userState({
            watchedEpisodes: count,
            airedEpisodes: 716,
            remainingEpisodes: 716 - count,
            nextEpisode,
            rating: 7,
            favorite: true,
            listIds: [9],
        });
    const current = (count: number) => ({
        'comic:1': root(count),
        ...Object.fromEntries(childKeys.map((key, index) => [key, userState({ watched: index < count, plays: index < count ? 1 : 0 })])),
    });
    setPageProps({ userLists: [], userStates: current(4) });
    const issuePage = { cards: issues, page: 1, pages: 36, selected: null, missing: false };
    const wrapper = mount(ComicDetails, { props: { comic: series, issuePage }, global: { stubs: titlePageStubs } });
    const modal = mount(WatchedModal);
    const confirm = mount(ConfirmDialog);
    const panel = wrapper.getComponent(MediaStatusPanel);
    const next = wrapper.getComponent(WatchNextPanel);
    const bars = wrapper.findAllComponents(MediaActionBar);
    const green = () => bars.filter((bar) => bar.find('button').attributes('style')?.includes('--color-action-watched'));
    const actions = useMediaActions();
    let count = 0;
    // A series write answers with the series only. The partial Inertia reload
    // is what clears the already mounted children after a cascade.
    answerWith((url) => new Response(JSON.stringify(url.includes('plays.index') ? { data: [] } : { data: {}, states: { 'comic:1': root(count) } })));
    const reload = vi.spyOn(router, 'reload').mockImplementation(((options: { only: string[]; onFinish: () => void }) => {
        if (options.only.includes('userStates')) reloadProps({ userStates: current(count) });
        options.onFinish();
    }) as never);
    try {
        expect(green()).toHaveLength(4);
        expect(panel.text()).toContain('Read 4 of 716 issues');
        expect(next.text()).toContain('#501');
        await panel.get('button').trigger('click');
        await vi.advanceTimersByTimeAsync(0);
        const unmark = screen()
            .findAll('button')
            .find((item) => item.text().startsWith('Mark as unread'));
        expect(unmark).toBeDefined();
        await unmark?.trigger('click');
        await vi.advanceTimersByTimeAsync(0);
        await buttonNamed(screen(), 'Mark as unread').trigger('click');
        await vi.advanceTimersByTimeAsync(500);
        expect(reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['userStates'] }));
        expect(sent[0]).toMatchObject({ url: '/ui.media.plays.destroy/comic/1', method: 'DELETE' });
        expect(green()).toHaveLength(0);
        expect(next.find('button').exists()).toBe(false);
        expect(panel.text()).toContain('Start reading');
        expect(panel.text()).not.toContain('0 of 716');
        for (const bar of bars) {
            count++;
            await bar.get('button[aria-label="Mark as read"]').trigger('click');
            const target = useMediaModals().modals.watched;
            expect(target?.ref).toBe(issues[count - 1]?.ref);
            await vi.advanceTimersByTimeAsync(0);
            await buttonNamed(screen(), 'Mark as read').trigger('click');
            await vi.advanceTimersByTimeAsync(500);
            expect(green()).toHaveLength(count);
            expect(panel.text()).toContain('Read ' + count + ' of 716 issues');
        }
        expect(actions.stateOf(series).value).toMatchObject({ favorite: true, rating: 7, listIds: [9] });
        expect(next.text()).toContain('#501');
    } finally {
        useMediaModals().close();
        reload.mockRestore();
        wrapper.unmount();
        modal.unmount();
        confirm.unmount();
        vi.useRealTimers();
    }
});

it('separates the full credits from the overview, keeping long lists folded', async () => {
    const details = comic({ extra: { creators: ['A'], creatorGroups: { 'Written by': ['A #1-4'], 'Art by': ['B', 'C', 'D', 'E', 'F #2'] } } });
    const wrapper = mount(ComicDetails, { props: { comic: details }, global: { stubs: titlePageStubs } });
    expect(wrapper.getComponent(OverviewSection).props('people')).toEqual([]);
    expect(wrapper.text()).toContain('Written by');
    expect(wrapper.text()).toContain('#1-4');
    expect(wrapper.text()).not.toContain('#2');
    await buttonNamed(wrapper, 'Show 1 more').trigger('click');
    expect(wrapper.text()).toContain('#2');
});

it('keeps edition headings and local links highlighted before expanding a long overview without fetching card data', async () => {
    vi.spyOn(HTMLElement.prototype, 'scrollHeight', 'get').mockReturnValue(300);
    vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(100);
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 200, 100));
    const visible = new DOMRect(0, 20, 80, 20);
    vi.spyOn(HTMLAnchorElement.prototype, 'getClientRects').mockReturnValue(Object.assign([visible], { item: () => visible }));
    const details = comic({
        overview: 'Editions\nTitle and insert',
        extra: {
            overviewParts: [
                { text: 'Editions', comicRef: null, issueId: null, characterRef: null, heading: 3 },
                { text: '\nTitle', comicRef: '19', issueId: null, characterRef: null, heading: null },
                { text: ' and ', comicRef: null, issueId: null, characterRef: null, heading: null },
                { text: 'insert', comicRef: null, issueId: '21', characterRef: null, heading: null },
            ],
        },
    });
    const wrapper = mount(ComicDetails, { props: { comic: details }, global: { stubs: titlePageStubs } });
    await flushPromises();
    const overview = wrapper.getComponent(OverviewSection);
    expect(overview.get('button').text()).toBe('Show more');
    expect(overview.get('a').classes()).toContain('text-brand-soft');
    expect(overview.get<HTMLAnchorElement>('a').element.inert).toBe(false);
    expect(overview.get('[role="heading"]').text()).toBe('Editions');
    expect(overview.findAll('a').map((link) => link.attributes('href'))).toEqual(['/title.details/comic/19', '/issue.link/21']);
    expect(overview.get('p').element.textContent).toBe('Editions\nTitle and insert');
    expect(sent).toHaveLength(0);
});
