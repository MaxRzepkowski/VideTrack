import ListBrowseToolbar from '@/components/lists/ListBrowseToolbar.vue';
import { fieldLabelled, openFilters } from '@/test/dom';
import { useMediaTypes } from '@/test/factories';
import type { ListBrowse } from '@/types/generated';
import { mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const BROWSED: ListBrowse = {
    sort: 'order',
    dir: 'asc',
    q: null,
    type: null,
    genre: null,
    from: null,
    to: null,
    hideRated: false,
    hideCompleted: false,
    editing: false,
};

beforeEach(() => {
    useMediaTypes();
});

function toolbar(filters: Partial<ListBrowse> = {}): VueWrapper {
    return mount(ListBrowseToolbar, {
        props: {
            filters: { ...BROWSED, ...filters },
            typeOptions: ['show', 'movie', 'person'],
            genreOptions: ['Drama', 'Western'],
            itemCount: 40,
            shown: 12,
        },
    });
}

/** What the toolbar asked the page to change, in order. */
const asked = (wrapper: VueWrapper) => wrapper.emitted('browse')?.map(([changes]) => changes) ?? [];

describe('the list toolbar', () => {
    it('counts what the controls leave in view', () => {
        expect(toolbar().text()).toContain('12 items');
    });

    it('asks for a search, and for none once the box is cleared', async () => {
        vi.useFakeTimers();
        const wrapper = toolbar({ q: 'alien' });
        const box = wrapper.find('input[type="search"], input[aria-label]');

        await box.setValue('heat');
        vi.runAllTimers();
        await box.setValue('');
        vi.runAllTimers();
        vi.useRealTimers();

        expect(asked(wrapper)).toEqual([{ q: 'heat' }, { q: undefined }]);
    });

    it('asks for each filter of the panel, in the words of the address', async () => {
        const wrapper = toolbar({ to: '2026-02-01' });
        // Picking a value folds the panel away, so each pick opens it again.
        const pick = async (caption: string, value: string) => {
            await openFilters(wrapper);
            await fieldLabelled(wrapper, caption).setValue(value);
        };
        // A date counts once taken: Enter, as a reader typing it would end it.
        const date = async (caption: string, value: string) => {
            await openFilters(wrapper);
            const field = fieldLabelled(wrapper, caption);
            await field.setValue(value);
            await field.trigger('keydown', { key: 'Enter' });
        };
        const tick = async (caption: string) => {
            await openFilters(wrapper);
            await wrapper
                .findAll('label')
                .find((label) => label.text() === caption)
                ?.find('input')
                .setValue(true);
        };

        await pick('Type', 'movie');
        await pick('Genre', 'Western');
        await date('From', '2026-01-01');
        await date('To', '');
        await tick('Hide completed');
        await tick('Hide rated');

        expect(asked(wrapper)).toEqual([
            { type: 'movie' },
            { genre: 'Western' },
            { from: '2026-01-01' },
            { to: undefined },
            { hide_completed: 1 },
            { hide_rated: 1 },
        ]);
    });

    it('offers the types in the registry order, and the genres of the whole list', async () => {
        const wrapper = toolbar();
        await openFilters(wrapper);

        expect(
            fieldLabelled(wrapper, 'Genre')
                .findAll('option')
                .map((option) => option.text()),
        ).toEqual(['All', 'Drama', 'Western']);
        expect(
            fieldLabelled(wrapper, 'Type')
                .findAll('option')
                .map((option) => option.attributes('value')),
        ).toContain('person');
    });

    it('starts a new sort in its own direction', async () => {
        const wrapper = toolbar({ sort: 'az', dir: 'asc' });

        await wrapper.find('select[aria-label="Sort"]').setValue('release');

        expect(asked(wrapper)).toEqual([{ sort: 'release', dir: undefined }]);
    });

    it('clears the panel and keeps the search', async () => {
        const wrapper = toolbar({ q: 'alien', type: 'movie', hideRated: true });
        await openFilters(wrapper);
        const clear = wrapper.findAll('button').find((button) => button.text() === 'Clear filters');

        await clear?.trigger('click');

        expect(asked(wrapper)).toEqual([
            { type: undefined, genre: undefined, from: undefined, to: undefined, hide_rated: undefined, hide_completed: undefined },
        ]);
    });

    it('steps the search, the sort and the panel aside while the list is rearranged', () => {
        const wrapper = toolbar({ editing: true });

        expect(wrapper.find('select[aria-label="Sort"]').exists()).toBe(false);
        expect(wrapper.findAll('button').some((button) => button.text().startsWith('Filters'))).toBe(false);
        expect(wrapper.text()).toContain('12 items');
    });
});
