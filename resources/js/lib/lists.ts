import type { ListBrowse } from '@/types/generated';
import type { UserList } from '@/types/media';
import { transChoice } from 'laravel-vue-i18n';

/** How many of the user's lists a title or a creator is on ("On 2 lists"); nothing when it is on none. */
export function onListsText(count: number): string | null {
    return count === 0 ? null : transChoice('media.on_count_list', count, { count: String(count) });
}

/** The system list behind "Backlog". */
export const WATCHLIST_KEY = 'watchlist';

/** The user's backlog among their lists, when they have one. */
export function backlogOf(lists: UserList[] | undefined): UserList | undefined {
    return (lists ?? []).find((list) => list.systemKey === WATCHLIST_KEY);
}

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
