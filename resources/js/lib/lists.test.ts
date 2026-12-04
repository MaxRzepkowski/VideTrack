import { backlogOf, listBrowseParams, onListsText } from '@/lib/lists';
import type { ListBrowse } from '@/types/generated';
import { describe, expect, it } from 'vitest';

describe('onListsText', () => {
    it('counts the lists a title is on, and says nothing when it is on none', () => {
        expect(onListsText(0)).toBeNull();
        expect(onListsText(1)).toBe('On 1 list');
        expect(onListsText(3)).toBe('On 3 lists');
    });
});

describe('backlogOf', () => {
    it('finds the system backlog among custom lists, and nothing without one', () => {
        const backlog = { id: 5, title: 'Watchlist', systemKey: 'watchlist', itemCount: 0 };

        expect(backlogOf([{ id: 3, title: 'Favourites', systemKey: null, itemCount: 0 }, backlog])).toBe(backlog);
        expect(backlogOf([{ id: 3, title: 'Favourites', systemKey: null, itemCount: 0 }])).toBeUndefined();
        expect(backlogOf(undefined)).toBeUndefined();
    });
});

describe('listBrowseParams', () => {
    const untouched: ListBrowse = {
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

    it('carries the sort and leaves out what narrows nothing', () => {
        expect(listBrowseParams(untouched)).toEqual({ sort: 'order', dir: 'asc' });
    });

    it('spells every control the way the address reads it', () => {
        const browsed: ListBrowse = {
            sort: 'az',
            dir: 'desc',
            q: 'alien',
            type: 'movie',
            genre: 'Drama',
            from: '2026-01-01',
            to: '2026-02-01',
            hideRated: true,
            hideCompleted: true,
            editing: true,
        };

        expect(listBrowseParams(browsed)).toEqual({
            sort: 'az',
            dir: 'desc',
            q: 'alien',
            type: 'movie',
            genre: 'Drama',
            from: '2026-01-01',
            to: '2026-02-01',
            hide_rated: '1',
            hide_completed: '1',
            edit: '1',
        });
    });

    it('changes what it is told to, and drops what is cleared', () => {
        expect(listBrowseParams({ ...untouched, q: 'alien' }, { q: undefined, page: 3 })).toEqual({ sort: 'order', dir: 'asc', page: '3' });
    });
});
