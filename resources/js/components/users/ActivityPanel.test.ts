import MediaGrid from '@/components/media/MediaGrid.vue';
import ActivityCaption from '@/components/users/ActivityCaption.vue';
import ActivityPanel from '@/components/users/ActivityPanel.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, fieldLabelled } from '@/test/dom';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import type { ActivitySort } from '@/types/generated';
import type { ActivityEntry, ActivityFilters } from '@/types/media';
import { router } from '@inertiajs/vue3';
import { CircleCheck, CircleOff } from '@lucide/vue';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/vue3', () => ({ router: { get: vi.fn() } }));

const filters = (overrides: Partial<ActivityFilters> = {}): ActivityFilters => ({
    sort: 'activity',
    dir: 'desc',
    q: null,
    group: 'grid',
    genre: null,
    type: null,
    status: null,
    from: null,
    to: null,
    hideRated: false,
    hideListed: false,
    byCompletions: false,
    ...overrides,
});

const entry = (overrides: Partial<ActivityEntry> = {}): ActivityEntry => ({
    id: null,
    at: '2026-10-01T20:00:00Z',
    media: mediaSummary({ title: 'Heat' }),
    day: null,
    rating: null,
    outcome: null,
    completions: null,
    ...overrides,
});

const HISTORY_SORTS: ActivitySort[] = ['activity', 'added', 'my_rating', 'community', 'title', 'release', 'runtime', 'completions'];

function panel(props: {
    filters: ActivityFilters;
    entries?: ActivityEntry[];
    sortOptions?: ActivitySort[];
    ownerRatingsShown?: boolean;
    isOwner?: boolean;
    removeLabel?: string | null;
    dayTotals?: InstanceType<typeof ActivityPanel>['$props']['dayTotals'];
    genreOptions?: string[];
}) {
    return mount(ActivityPanel, {
        props: {
            routeName: 'users.history',
            username: 'alex',
            ownerName: 'Alex',
            isOwner: true,
            entries: [entry()],
            pagination: null,
            genreOptions: props.genreOptions ?? [],
            typeOptions: [],
            sortLabel: 'Mark date',
            withStatus: true,
            sortOptions: HISTORY_SORTS,
            ownerRatingsShown: false,
            ...props,
        },
        global: {
            stubs: {
                MediaCard: true,
                SearchInput: true,
                TypeFilter: true,
                PageToolbar: { template: '<div><slot name="filters" /><slot name="sort" /><slot name="view" /></div>' },
            },
        },
    });
}

it('marks only withdrawn parts in the history and keeps their viewing date', () => {
    const media = mediaSummary({ type: 'episode', ref: 'archived-42', extra: { removedFromShow: '10' } });
    const wrapper = panel({ filters: filters(), entries: [entry({ id: 1, media }), entry({ id: 2 })] });
    const captions = wrapper.findAllComponents(ActivityCaption).map((caption) => caption.text());

    expect(captions).toHaveLength(2);
    expect(captions[0]).toContain('Removed at source');
    expect(captions[0]).toContain('2026');
    expect(captions[1]).not.toContain('Removed at source');
});

it('says why it shows nothing: the search, the filters, or nothing yet', () => {
    const empty = (narrowed: Partial<ActivityFilters>) => panel({ filters: filters(narrowed), entries: [] }).text();

    expect(empty({ q: 'lost' })).toContain('No results for “lost”.');
    expect(empty({ hideRated: true })).toContain('Nothing matches these filters.');
    expect(empty({})).toContain('Nothing here yet.');
});

const sortSelect = (wrapper: ReturnType<typeof panel>) => wrapper.find('select[aria-label="Sort"]');

const cards = (wrapper: ReturnType<typeof panel>): string => wrapper.findComponent(MediaGrid).text();

beforeEach(() => {
    useMediaTypes();
    vi.clearAllMocks();
});

describe('ActivityPanel', () => {
    it('lists the axes the server offers, each by its name', () => {
        const options = sortSelect(panel({ filters: filters(), sortOptions: ['activity', 'owner_rating', 'completions'], isOwner: false }))
            .findAll('option')
            .map((option) => option.text());

        expect(options).toEqual(['Mark date', 'Alex’s rating', 'Times finished']);
    });

    it('captions a title with how many times it was finished', () => {
        const wrapper = panel({ filters: filters({ sort: 'completions', byCompletions: true }), entries: [entry({ completions: 3 })] });

        expect(wrapper.text()).toContain('3×');
        expect(wrapper.text()).toContain('Finished 3 times');
    });

    it('marks every entry of a mixed history with how its attempt closed', { timeout: AXE_TIMEOUT }, async () => {
        const wrapper = panel({
            filters: filters(),
            entries: [entry({ id: 1, outcome: 'completed' }), entry({ id: 2, outcome: 'dropped' }), entry({ id: 3 })],
        });
        const captions = wrapper.findAllComponents(ActivityCaption);

        expect(captions.map((caption) => caption.text())).toEqual([
            expect.stringContaining('Completed'),
            expect.stringContaining('Dropped'),
            expect.not.stringMatching(/Completed|Dropped/),
        ]);
        expect(captions.map((caption) => [caption.findComponent(CircleCheck).exists(), caption.findComponent(CircleOff).exists()])).toEqual([
            [true, false],
            [false, true],
            [false, false],
        ]);
        await expectAccessible(wrapper.findComponent(MediaGrid));
    });

    it('starts a newly picked axis in its natural direction', async () => {
        const wrapper = panel({ filters: filters({ sort: 'title', dir: 'asc' }) });

        await sortSelect(wrapper).setValue('completions');

        expect(router.get).toHaveBeenCalledWith(expect.any(String), { group: 'grid', sort: 'completions' }, expect.anything());
    });

    it('drops the completed or dropped filter while counting completions, and only then', () => {
        const counting = panel({ filters: filters({ sort: 'completions', status: 'dropped', byCompletions: true }) });
        const timeline = panel({ filters: filters({ sort: 'completions', group: 'day' }) });

        expect(counting.text()).not.toContain('Status');
        expect(timeline.text()).toContain('Status');
    });

    it('tells a visitor the hide toggles judge their own library', () => {
        const visitor = panel({ filters: filters(), isOwner: false });

        expect(visitor.text()).toContain('Hide rated by me');
        expect(visitor.text()).toContain('Hide on my lists');

        const owner = panel({ filters: filters() });
        expect(owner.text()).toContain('Hide rated');
        expect(owner.text()).not.toContain('by me');
        expect(owner.text()).not.toContain('my lists');
    });

    it("puts the owner's rating under the card instead of the date when the server says so", () => {
        const shown = cards(
            panel({ filters: filters({ sort: 'my_rating' }), entries: [entry({ rating: 8 })], ownerRatingsShown: true, isOwner: false }),
        );
        expect(shown).toContain('Alex rated it 8');
        expect(shown).not.toContain('2026');

        const dated = cards(panel({ filters: filters(), entries: [entry({ rating: 8 })], isOwner: false }));
        expect(dated).not.toContain('rated it');
        expect(dated).toContain('2026');
    });

    it('says so when the owner has not rated the title', () => {
        const caption = cards(panel({ filters: filters({ sort: 'owner_rating' }), entries: [entry()], ownerRatingsShown: true, isOwner: false }));

        expect(caption).toContain('–');
        expect(caption).toContain('Alex has not rated it');
    });

    it('hands the entry up when its owner removes it, by a button named with the title', async () => {
        const removable = entry({ id: 7 });
        const wrapper = panel({ filters: filters(), entries: [removable], removeLabel: 'Remove this play' });

        await wrapper.find('button[aria-label="Remove this play: Heat"]').trigger('click');

        expect(wrapper.emitted('remove')).toEqual([[removable]]);
    });
});

describe('grouped by day', () => {
    const DAYS = [
        entry({ id: 1, day: '2026-10-09', media: mediaSummary({ ref: '1', title: 'Heat' }) }),
        entry({ id: 2, day: '2026-10-09', media: mediaSummary({ ref: '2', title: 'Ronin' }) }),
        entry({ id: 3, day: '2026-10-08', media: mediaSummary({ type: 'book', ref: '3', title: 'Dune' }) }),
    ];

    it('heads each day with the date and what it cost, watching and playing told apart', () => {
        const wrapper = panel({
            filters: filters({ group: 'day' }),
            entries: DAYS,
            dayTotals: { '2026-10-09': { watch: 290, minutes: 90 }, '2026-10-08': { pages: 285 } },
        });

        expect(wrapper.findAll('h2').map((heading) => heading.text())).toEqual(['Friday, October 9, 2026', 'Thursday, October 8, 2026']);
        expect(wrapper.text()).toMatch(/Time watched:\s*4h 50min.*Playtime:\s*1h 30min.*285 pages/);
    });

    it('heads what has no date with its own group, and says so under each card', () => {
        const entries = [...DAYS, entry({ id: 4, at: null, day: '', media: mediaSummary({ ref: '4', title: 'Alien' }) })];
        const byDay = panel({ filters: filters({ group: 'day' }), entries });

        expect(byDay.findAll('h2').map((heading) => heading.text())).toEqual([
            'Friday, October 9, 2026',
            'Thursday, October 8, 2026',
            'Date unknown',
        ]);
        expect(byDay.findAllComponents(ActivityCaption).at(-1)?.text()).toContain('Date unknown');
        expect(panel({ filters: filters(), entries }).findAll('h2')).toHaveLength(0);
    });

    it('switches to the grid with a visit, and stays put when the grouping is already on', async () => {
        const wrapper = panel({ filters: filters({ group: 'day' }), entries: DAYS });
        await buttonNamed(wrapper, 'Grouped by day').trigger('click');
        expect(router.get).not.toHaveBeenCalled();

        await buttonNamed(wrapper, 'Grid').trigger('click');
        expect(router.get).toHaveBeenCalledWith('/users.history/alex', { sort: 'activity', dir: 'desc', group: 'grid' }, expect.anything());
    });
});

describe('the filters', () => {
    /** The query of the visit the last control change made. */
    function lastVisit(): unknown {
        const call = vi.mocked(router.get).mock.lastCall;

        if (call === undefined) {
            throw new Error('No control change made a visit.');
        }

        return call[1];
    }

    it('send what is picked, leaving out what is empty and starting from the first page', async () => {
        const wrapper = panel({ filters: filters({ q: 'heat', genre: 'Crime' }), genreOptions: ['Crime', 'Drama'] });

        const from = wrapper.find('input[type="date"]');
        await from.setValue('2026-01-01');
        await from.trigger('keydown', { key: 'Enter' });

        expect(lastVisit()).toEqual({ sort: 'activity', dir: 'desc', group: 'grid', q: 'heat', genre: 'Crime', from: '2026-01-01' });
    });

    it('turn a hide toggle on, and off again', async () => {
        await panel({ filters: filters() }).find('input[type="checkbox"]').trigger('change');
        expect(lastVisit()).toMatchObject({ hide_rated: 1 });

        await panel({ filters: filters({ hideRated: true }) })
            .find('input[type="checkbox"]')
            .trigger('change');
        expect(lastVisit()).not.toHaveProperty('hide_rated');
    });

    it('narrow to completed or dropped attempts', async () => {
        const wrapper = panel({ filters: filters() });
        await fieldLabelled(wrapper, 'Status').setValue('dropped');

        expect(lastVisit()).toMatchObject({ status: 'dropped' });
    });
});
