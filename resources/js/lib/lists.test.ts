import { backlogOf, createList, createListWithEntry, duplicateList, listBrowseParams, onListsText } from '@/lib/lists';
import { answerWith, refusal, sent } from '@/test/http';
import type { ListBrowse } from '@/types/generated';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

describe('making a list', () => {
    it('names the new list and leaves the answer to be read again', async () => {
        const answer = { data: { id: 9 }, states: {} };
        answerWith(() => new Response(JSON.stringify(answer), { status: 201 }));

        const created = await createList('Weekend');
        const copied = await duplicateList(4);

        expect(sent).toEqual([
            { url: '/ui.lists.store', method: 'POST', body: { title: 'Weekend' } },
            { url: '/ui.lists.duplicate/4', method: 'POST', body: undefined },
        ]);
        expect([created.id, copied.id]).toEqual([9, 9]);
        expect(await created.response.json()).toEqual(answer);
    });

    it('has no list to name when the server refused it, and hands over the refusal', async () => {
        answerWith(() => refusal('The title is taken.'));

        const { id, response } = await createList('Weekend');

        expect(id).toBeNull();
        expect(response.status).toBe(422);
    });

    it('returns the refusal to add the entry so the caller can show the reason', async () => {
        const denied = refusal('This item is unavailable.');
        answerWith((url) => (url === '/ui.lists.store' ? new Response(JSON.stringify({ data: { id: 9 } }), { status: 201 }) : denied));

        const response = await createListWithEntry('Weekend', (list) => `/attach/${list}`);

        expect(sent[1]).toEqual({ url: '/attach/9', method: 'PUT', body: undefined });
        expect(response).toBe(denied);
        expect(response.bodyUsed).toBe(false);
    });
});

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
