import { countLabel } from '@/lib/counts';
import { jsonFetch, readData } from '@/lib/http';
import type { ListBrowse } from '@/types/generated';
import type { UserList } from '@/types/media';

/** How many of the user's lists a title or a creator is on ("On 2 lists"); nothing when it is on none. */
export function onListsText(count: number): string | null {
    return count === 0 ? null : countLabel('media.on_count_list', count);
}

/** The system list behind "Backlog". */
export const WATCHLIST_KEY = 'watchlist';

/** The user's backlog among their lists, when they have one. */
export function backlogOf(lists: UserList[] | undefined): UserList | undefined {
    return (lists ?? []).find((list) => list.systemKey === WATCHLIST_KEY);
}

/** The answer to a request that makes a list, its body still unread, and the new list's id; null when it was refused. */
export interface MadeList {
    response: Response;
    id: number | null;
}

async function made(request: Promise<Response>): Promise<MadeList> {
    const response = await request;

    return { response, id: response.ok ? (await readData<Pick<UserList, 'id'>>(response.clone())).id : null };
}

export const createList = (title: string): Promise<MadeList> => made(jsonFetch(route('ui.lists.store'), { method: 'POST', body: { title } }));

/** A page can lose its membership data while the list is being made. Only add to the new list. */
export async function createListWithEntry(title: string, attachUrl: (list: number) => string): Promise<Response> {
    const { response, id } = await createList(title);

    return id === null ? response : jsonFetch(attachUrl(id), { method: 'PUT' });
}

export const duplicateList = (list: number): Promise<MadeList> => made(jsonFetch(route('ui.lists.duplicate', { list }), { method: 'POST' }));

/** A query parameter of a list's address; `undefined` leaves it out. */
export type ListBrowseParams = Record<string, string | number | undefined>;

/**
 * The address a list is browsed at, from how it is browsed now, with
 * `overrides` changed: the page's controls, the page number and the downloads
 * all read it. Empty values stay out of the address.
 */
export function listBrowseParams(filters: ListBrowse, overrides: ListBrowseParams = {}): Record<string, string> {
    const params: ListBrowseParams = {
        sort: filters.sort,
        dir: filters.dir,
        q: filters.q ?? undefined,
        type: filters.type ?? undefined,
        genre: filters.genre ?? undefined,
        from: filters.from ?? undefined,
        to: filters.to ?? undefined,
        hide_rated: filters.hideRated ? 1 : undefined,
        hide_completed: filters.hideCompleted ? 1 : undefined,
        edit: filters.editing ? 1 : undefined,
        ...overrides,
    };

    return Object.fromEntries(
        Object.entries(params)
            .filter((entry): entry is [string, string | number] => entry[1] !== undefined && entry[1] !== '')
            .map(([key, value]) => [key, String(value)]),
    );
}
