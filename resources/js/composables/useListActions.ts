import { jsonFetch } from '@/lib/http';
import { viewerUsername } from '@/lib/pageContext';
import { listUrl } from '@/lib/urls';
import { writeLibrary, writeLibraryAndLeave, writeList } from '@/stores/library';
import { router } from '@inertiajs/vue3';

/** What a list's own form sends: its name, its line and who may see it. */
export interface ListFields {
    title: string | null;
    description: string | null;
    is_public: boolean;
}

/**
 * A value of a list write read when the write's turn comes, from the page as
 * the list's earlier writes left it: two quick steps down move a card two
 * places, not one. Null when, by then, there is nothing left to send.
 */
export type ReadAtSend<T> = () => T | null;

/** A request built from a value read at send time; none when there is no value. */
function atSend<T>(read: ReadAtSend<T>, send: (value: T) => Promise<Response>): () => Promise<Response | null> {
    return () => {
        const value = read();

        return value === null ? Promise.resolve(null) : send(value);
    };
}

/**
 * The lists themselves, written through API v1 like every write of the
 * library: one list's writes one at a time, the page's own props reloaded
 * after each, and a refusal told in the server's words. A write that makes a
 * list goes to it; deleting one goes to the viewer's lists, without reading
 * the gone list again.
 */
export function useListActions() {
    /** A write that answers a new list, and the list's id once it landed. */
    async function made(send: () => Promise<Response>): Promise<number | null> {
        let id: number | null = null;

        const landed = await writeLibrary(async () => {
            const response = await send();

            if (response.ok) {
                id = ((await response.clone().json()) as { data: { id: number } }).data.id;
            }

            return response;
        });

        return landed ? id : null;
    }

    async function goToMade(send: () => Promise<Response>): Promise<boolean> {
        const id = await made(send);

        if (id !== null) {
            // A list made here is the viewer's own, so it lives under them.
            router.visit(listUrl(viewerUsername(), id));
        }

        return id !== null;
    }

    return {
        create: (title: string): Promise<boolean> => goToMade(() => jsonFetch(route('ui.lists.store'), { method: 'POST', body: { title } })),

        duplicate: (list: number): Promise<boolean> => goToMade(() => jsonFetch(route('ui.lists.duplicate', { list }), { method: 'POST' })),

        update: (list: number, fields: ReadAtSend<ListFields>): Promise<boolean> =>
            writeList(
                list,
                atSend(fields, (body) => jsonFetch(route('ui.lists.update', { list }), { method: 'PATCH', body })),
                ['list'],
            ),

        destroy: (list: number): Promise<boolean> =>
            writeLibraryAndLeave(
                () => jsonFetch(route('ui.lists.destroy', { list }), { method: 'DELETE' }),
                route('users.lists', { user: viewerUsername() }),
            ),

        /** `item` is null once it is off the list: a second click on a card already gone sends nothing. */
        removeItem: (list: number, item: ReadAtSend<number>): Promise<boolean> =>
            writeList(
                list,
                atSend(item, (id) => jsonFetch(route('ui.lists.items.destroy', { list, item: id }), { method: 'DELETE' })),
            ),

        reorder: (listIds: number[]): Promise<boolean> =>
            writeLibrary(() => jsonFetch(route('ui.lists.reorder'), { method: 'PUT', body: { list_ids: listIds } }), ['lists']),

        /** One position to a place in the manual order, 1 being the first: a page of a long list never holds the whole order. */
        moveItem: (list: number, item: number, position: ReadAtSend<number>): Promise<boolean> =>
            writeList(
                list,
                atSend(position, (place) => jsonFetch(route('ui.lists.items.move', { list, item }), { method: 'PUT', body: { position: place } })),
            ),
    };
}
