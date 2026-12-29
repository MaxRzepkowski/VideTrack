import CounterProgress from '@/components/dashboard/CounterProgress.vue';
import PlayingCard from '@/components/dashboard/PlayingCard.vue';
import ComicIssues from '@/components/media/ComicIssues.vue';
import MediaActionBar from '@/components/media/MediaActionBar.vue';
import { useReadingShelf } from '@/composables/useIssueCovers';
import { useMediaActions } from '@/composables/useMediaActions';
import { episodePointer, mediaSummary, useMediaTypes, userPreferences, userState } from '@/test/factories';
import { answerWith, landed, reloadAtOnce } from '@/test/http';
import { reloadProps, setPageProps, setPreferences } from '@/test/page';
import type { MediaSummary, PlayingEntry } from '@/types/media';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

beforeEach(() => {
    useMediaTypes();
    reloadAtOnce();
});

const HADES = mediaSummary({ type: 'game', ref: 'g1', title: 'Hades', year: 2020 });
const DUNE = mediaSummary({ type: 'book', ref: 'b1', title: 'Dune', year: null, progressTotal: 400 });

function card(media: MediaSummary, progress: number | null, entryProgress: number | null = progress) {
    setPageProps({ userStates: { [`${media.type}:${media.ref}`]: userState({ status: 'in_progress', progress }) } });
    const entry: PlayingEntry = { media, progress: entryProgress, nextPart: null, remainingShare: null, at: null };

    return mount(PlayingCard, {
        props: { entry },
        global: { stubs: { Link: false, MediaActionBar: true, CardBusyOverlay: true } },
    });
}

// The bar has no words of its own: its fill is how far through the title is.
const bar = (wrapper: ReturnType<typeof card>) => wrapper.find('[style*="width"]');

describe('PlayingCard', () => {
    it('captions a game with the hours played, without a bar to fill', () => {
        const wrapper = card(HADES, 90);

        expect(wrapper.text()).toContain('1.5h');
        expect(wrapper.text()).toContain('2020');
        expect(bar(wrapper).exists()).toBe(false);
    });

    it('fills the bar of a book as far as the page it is on', () => {
        const wrapper = card(DUNE, 100);

        expect(bar(wrapper).attributes('style')).toContain('width: 25%');
        expect(wrapper.text()).toContain('Page 100 of 400');
    });

    it('reads the counter from the latest answer, so one taken back reads as none', () => {
        expect(card(DUNE, null, 100).text()).toContain('No reading progress yet');
    });

    it('stands in for a year it does not know', () => {
        expect(card(DUNE, 10).text()).toContain('N/A');
    });
});

const series = mediaSummary({ type: 'comic', ref: '42', title: 'The Signal', posterPath: '/series.jpg', progressTotal: 716 });
const issue = mediaSummary({
    type: 'issue',
    ref: '42:99',
    number: 503,
    extra: { issueNumber: '501A' },
    title: 'A new day',
    posterPath: '/issue.jpg',
});

function reading(nextPart: MediaSummary | null, media = series) {
    return mount(PlayingCard, {
        props: { entry: { media, nextPart, progress: 2, remainingShare: null, at: null } },
        global: { stubs: { Link: false, MediaActionBar: true, CardBusyOverlay: true } },
    });
}

it('links the issue by its printed number with its own rating and actions and a separate link to the series', () => {
    setPageProps({
        userStates: { 'issue:42:99': userState({ rating: 8 }), 'comic:42': userState({ rating: 6, watchedEpisodes: 2, airedEpisodes: 716 }) },
    });
    const wrapper = reading(issue);
    expect(wrapper.text()).toContain('#501A');
    expect(wrapper.text()).not.toContain('503');
    expect(wrapper.text()).not.toContain('Read 2 of 716');
    expect(wrapper.findComponent(CounterProgress).exists()).toBe(false);
    expect(wrapper.get('img').attributes('src')).toContain('/issue.jpg');
    expect(wrapper.get('a[data-card-link]').attributes('href')).toBe('/issue.details/42/99');
    expect(wrapper.get('a[data-card-link]').text()).toContain('A new day');
    expect(wrapper.get('a[href="/title.details/comic/42"]').text()).toContain('The Signal');
    expect(wrapper.getComponent(MediaActionBar).props('media')).toMatchObject({ type: 'issue', ref: '42:99' });
    expect(wrapper.findComponent({ name: 'UserRatingBadge' }).props('rating')).toBe(8);
});

it('can show the series cover without changing the action target or destination', () => {
    setPreferences({ reading_cover: 'series' });
    const wrapper = reading(issue);
    expect(wrapper.get('img').attributes('src')).toContain('/series.jpg');
    expect(wrapper.get('a[data-card-link]').attributes('href')).toBe('/issue.details/42/99');
    expect(wrapper.getComponent(MediaActionBar).props('media')).toMatchObject({ type: 'issue', ref: '42:99' });
    expect(
        reading(issue, { ...series, posterPath: null })
            .get('img')
            .attributes('src'),
    ).toContain('/issue.jpg');
});

it('falls back to the available art and leaves a series link while its index is unavailable', () => {
    expect(
        reading({ ...issue, posterPath: null })
            .get('img')
            .attributes('src'),
    ).toContain('/series.jpg');
    const card = reading(null);
    expect(card.get('a[data-card-link]').attributes('href')).toBe('/title.details/comic/42');
    expect(card.findComponent(CounterProgress).exists()).toBe(false);
});

it('uses a matching cover learned in the gallery when Back restores an older shelf, without another request', () => {
    window.sessionStorage.clear();
    const saved = new Map<string | undefined, unknown>([['libraryWrites', 0]]);
    vi.spyOn(router, 'remember').mockImplementation((value, key) => saved.set(key, value));
    vi.spyOn(router, 'restore').mockImplementation((key) => saved.get(key));
    const missing = { ...issue, posterPath: null };
    const other = { ...missing, ref: '91:99' };
    const entry = { media: series, nextPart: missing, progress: 5, remainingShare: null, at: null };
    setPageProps({ comic: series, readingEntry: entry });
    const gallery = shallowMount(ComicIssues, {
        props: { comic: series, issues: { cards: [issue], page: 1, pages: 1, selected: null, missing: false } },
    });

    reloadProps({
        playing: [
            { media: series, nextPart: missing },
            { media: { ...series, ref: '91' }, nextPart: other },
            { media: DUNE, nextPart: null },
        ],
    });
    gallery.unmount();

    expect(saved.size).toBe(2);
    const playing = [entry, { ...entry, media: { ...series, ref: '91' }, nextPart: other }];
    const restored = useReadingShelf(() => playing).value;
    expect(restored.map((row) => row.media.ref)).toEqual(['42', '91']);
    expect(
        reading(restored[0]?.nextPart ?? null)
            .get('img')
            .attributes('src'),
    ).toContain('/issue.jpg');
    expect(reading(other).get('img').attributes('src')).toContain('/series.jpg');
    expect(
        reading({ ...issue, posterPath: '/updated.jpg' })
            .get('img')
            .attributes('src'),
    ).toContain('/updated.jpg');
    setPreferences({ reading_cover: 'series' });
    expect(reading(missing).get('img').attributes('src')).toContain('/series.jpg');
    expect(router.reload).not.toHaveBeenCalled();
});

it.each([
    { date: '2034-01-15', old: '42:99', next: null, status: null },
    { date: '2034-01-15', old: '42:99', next: '42:100', status: null },
    { date: '1994-01-15', old: '42:99', next: '42:99', status: null },
    { date: '2026-10-01', old: '42:101', next: '42:99', status: null },
    { date: '2026-10-01', old: null, next: '42:99', status: null },
    { date: '2026-10-01', old: '42:99', next: '42:99', status: 'in_progress' },
    { date: '2026-10-01', old: null, next: null, status: 'on_hold' },
    { date: '2026-10-01', old: null, next: null, status: 'dropped' },
] as const)('restores the server reading preview on Back without a request ($date, $old to $next, $status)', async ({ date, old, next, status }) => {
    window.sessionStorage.clear();
    const rememberedState: Record<string, unknown> = { libraryWrites: 0 };
    vi.spyOn(router, 'remember').mockImplementation((value, key = 'default') => {
        rememberedState[key] = value;
    });
    vi.spyOn(router, 'restore').mockImplementation((key = 'default') => rememberedState[key]);
    const first = { ...issue, releaseDate: date, extra: { issueNumber: '0' } };
    const nextEpisode = next === null ? null : episodePointer({ type: first.type, ref: next });
    const row = (part: MediaSummary): PlayingEntry => ({ media: series, nextPart: part, remainingShare: 0.1, progress: 5, at: null });
    const readingEntry = next ? row({ ...first, ref: next }) : null;
    const state = userState({ nextEpisode, status, inProgress: !!next });
    setPageProps({ comic: series, readingEntry, userStates: { 'comic:42': state, 'issue:42:99': userState({ rating: 7 }) } });
    const gallery = shallowMount(ComicIssues, {
        props: { comic: series, issues: { cards: [first], page: 1, pages: 1, selected: null, missing: false } },
    });

    const playing = old ? [row({ ...issue, ref: old })] : [];
    reloadProps({
        playing,
        userStates: old ? { 'comic:42': userState({ nextEpisode: episodePointer({ type: issue.type, ref: old }) }) } : {},
    });
    gallery.unmount();
    const detail = { type: 'history', page: { rememberedState } };
    document.dispatchEvent(new CustomEvent('inertia:navigate', { detail }));
    await flushPromises();
    const restored = useReadingShelf(() => playing).value;
    expect(restored).toEqual(readingEntry ? [readingEntry] : []);
    if (next === '42:99') {
        const card = reading(restored[0]?.nextPart ?? null);
        expect(card.text()).toContain('#0');
        expect(card.findComponent({ name: 'UserRatingBadge' }).props('rating')).toBe(7);
    }
    expect(router.reload).not.toHaveBeenCalled();
});

it('never carries an image from the gallery to another account', () => {
    const remember = vi.spyOn(router, 'remember').mockImplementation(() => undefined);
    setPageProps({ comic: series });
    const gallery = shallowMount(ComicIssues, {
        props: { comic: series, issues: { cards: [issue], page: 1, pages: 1, selected: null, missing: false } },
    });

    reloadProps({ auth: { user: { id: 2, preferences: userPreferences() } }, playing: [{ nextPart: { ...issue, posterPath: null } }] });
    gallery.unmount();
    expect(remember).not.toHaveBeenCalled();
});

it('advances to the next issue only when the previous write finishes', async () => {
    vi.useFakeTimers({ now: Date.now(), toFake: ['Date', 'setTimeout', 'clearTimeout'] });
    let finish: (response: Response) => void = () => undefined;
    answerWith(() => new Promise((resolve) => (finish = resolve)));
    const wrapper = reading(issue);
    useMediaActions().markWatchedShortcut(issue);
    await flushPromises();

    const nextPart = { ...issue, ref: '42:100', extra: { issueNumber: '502' } };
    await wrapper.setProps({ entry: { ...wrapper.props('entry'), nextPart } });
    expect(wrapper.text()).toContain('#501A');
    finish(landed());
    await flushPromises();
    vi.runAllTimers();
    await flushPromises();
    expect(wrapper.text()).toContain('#502');
    expect(wrapper.get('a[data-card-link]').attributes('href')).toBe('/issue.details/42/100');
});
