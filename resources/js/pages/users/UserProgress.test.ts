import UserProgress from '@/pages/users/UserProgress.vue';
import * as pageReloads from '@/stores/pageReloads';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, fieldLabelled, openFilters } from '@/test/dom';
import { episodePointer, mediaSummary, profile, upNextEntry, useMediaTypes } from '@/test/factories';
import { appLayoutStub } from '@/test/stubs';
import type { ProgressEntry } from '@/types/media';
import { router } from '@inertiajs/vue3';
import { mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';

type Filters = InstanceType<typeof UserProgress>['$props']['filters'];

let get: MockInstance<typeof router.get>;

beforeEach(() => {
    useMediaTypes();
    get = vi.spyOn(router, 'get').mockImplementation(() => undefined);
});

/** Where each control change went, and with which query. */
const visits = () => get.mock.calls.map(([url, params]) => ({ url, params }));

const entry = (title: string, fields: Partial<ProgressEntry> = {}): ProgressEntry => ({
    id: null,
    at: null,
    section: 'in_progress',
    media: mediaSummary({ type: 'show', ref: title, title }),
    ...fields,
});

function page(entries: ProgressEntry[], filters: Partial<Filters> = {}): VueWrapper {
    return mount(UserProgress, {
        props: { profile: profile(), entries, types: [], filters: { type: null, status: null, q: null, sort: 'activity', dir: 'asc', ...filters } },
        global: {
            stubs: {
                AppLayout: appLayoutStub,
                UserHeader: true,
                // The cards have tests of their own; here they are the title in their place.
                MediaCard: { props: ['media', 'subtitle'], template: '<article>{{ media.title }} {{ (subtitle ?? []).join(" ") }}</article>' },
                UpNextCard: { props: ['entry'], template: '<article>Up next: {{ entry.show.title }}</article>' },
            },
        },
    });
}

it('asks for the filters again after a write, as the server drops a type that has left the shelves', () => {
    const named = vi.spyOn(pageReloads, 'reloadAfterWrites');

    page([]);

    expect(named).toHaveBeenCalledWith(expect.arrayContaining(['entries', 'filters']));
});

describe('the shelves', () => {
    it('shows what is under way first and what is on hold after it, each under its heading', () => {
        const progress = page([entry('Dark', { section: 'on_hold' }), entry('Severance', { section: 'in_progress' })]);

        expect(progress.findAll('h2').map((heading) => heading.text())).toEqual(['In progress', 'On hold']);
        expect(progress.findAll('article').map((card) => card.text())).toEqual(['Severance', 'Dark']);
    });

    it('needs no heading while nothing is on hold', () => {
        expect(page([entry('Severance')]).findAll('h2')).toHaveLength(0);
    });

    it('lets a show in the middle ride on its Up Next card', () => {
        expect(
            page([entry('Severance', { upNext: upNextEntry() })])
                .find('article')
                .text(),
        ).toBe('Up next: Severance');
    });

    it('names the episode a show is up to and how far through it is', () => {
        const progress = page([
            entry('Dark', {
                nextEpisode: episodePointer({ seasonNumber: 2, number: 4, title: 'The Travelers' }),
                watchedEpisodes: 11,
                airedEpisodes: 26,
            }),
        ]);

        expect(progress.find('article').text()).toBe('Dark S02E04 The Travelers');
        expect(progress.find('[role="progressbar"]').attributes('aria-valuetext')).toBe('11 of 26 episodes watched');
    });

    it('says the search or the filters found nothing, or that there is nothing yet', () => {
        expect(page([], { q: 'lost' }).text()).toContain('No results for “lost”.');
        expect(page([], { status: 'on_hold' }).text()).toContain('Nothing matches these filters.');
        expect(page([]).text()).toContain('Nothing here yet.');
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const progress = mount(UserProgress, {
            props: {
                profile: profile({ memberSince: '2026-01-01' }),
                entries: [
                    entry('Severance', { section: 'in_progress', upNext: upNextEntry() }),
                    entry('Dark', {
                        section: 'in_progress',
                        media: mediaSummary({ type: 'show', ref: 'dark', title: 'Dark', posterPath: '/dark.jpg' }),
                        nextEpisode: episodePointer({ seasonNumber: 2, number: 4, title: 'The Travelers' }),
                        watchedEpisodes: 11,
                        airedEpisodes: 26,
                    }),
                    entry('Hades', { section: 'on_hold', media: mediaSummary({ type: 'game', ref: 'hades', title: 'Hades' }), progress: 90 }),
                ],
                types: [
                    { type: 'show', count: 2 },
                    { type: 'game', count: 1 },
                ],
                filters: { type: null, status: null, q: null, sort: 'activity', dir: 'asc' },
            },
            global: { stubs: { AppLayout: appLayoutStub } },
        });

        await openFilters(progress);

        await expectAccessible(progress);
    });
});

describe('the controls', () => {
    it('narrow to one shelf with a visit, keeping what else was chosen', async () => {
        const progress = page([entry('Dark')], { type: 'show', q: 'dar' });

        await openFilters(progress);
        await fieldLabelled(progress, 'Status').setValue('on_hold');

        expect(visits()).toEqual([{ url: '/users.progress/alex', params: { type: 'show', status: 'on_hold', q: 'dar' } }]);
    });

    it('send a sort only when it is not the default, with its direction', async () => {
        const progress = page([entry('Dark')]);

        await progress.find('select[aria-label="Sort"]').setValue('remaining');

        expect(visits()).toEqual([{ url: '/users.progress/alex', params: { sort: 'remaining' } }]);
    });

    it('clear the filters but leave the search as it was', async () => {
        const progress = page([entry('Dark')], { type: 'game', status: 'on_hold', q: 'dar' });

        await openFilters(progress);
        await buttonNamed(progress, 'Clear filters').trigger('click');

        expect(visits()).toEqual([{ url: '/users.progress/alex', params: { q: 'dar' } }]);
    });
});

it.each(['on_hold', 'in_progress'] as const)('shows issue numbers and reading counts for %s comics', (section) => {
    const media = mediaSummary({ type: 'comic', ref: '42', title: 'The Signal' });
    const progress = page([
        entry(media.title, {
            media,
            section,
            watchedEpisodes: 1,
            airedEpisodes: 5,
            remainingEpisodes: 2,
            skippedEpisodes: 2,
            nextEpisode: episodePointer({ type: 'issue', ref: '42:99', number: 4, issueNumber: '500A', title: 'Echo', seasonNumber: null }),
        }),
    ]);
    expect(progress.find('article').text()).toContain('#500A Echo');
    expect(progress.get('[role="progressbar"]').attributes('aria-valuetext')).toBe('Read 1 of 5 issues');
    expect(progress.text()).toContain('2 remaining');
});
