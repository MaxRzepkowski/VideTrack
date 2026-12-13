import { useListActions } from '@/composables/useListActions';
import { reloadAfterWrites } from '@/stores/pageReloads';
import { answerWith, sent } from '@/test/http';
import { setPageProps } from '@/test/page';
import { router } from '@inertiajs/vue3';
import { flushPromises } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';

vi.mock('@/lib/http', () => import('@/test/http'));

let visits: string[] = [];
let reloads: string[][] = [];

beforeEach(() => {
    visits = [];
    reloads = [];
    setPageProps({ auth: { user: { username: 'ana' } } });
    vi.spyOn(router, 'visit').mockImplementation(((url: string) => visits.push(url)) as never);
    vi.spyOn(router, 'reload').mockImplementation(((options: { only: string[]; onFinish: () => void }) => {
        reloads.push(options.only);
        options.onFinish();
    }) as never);
});

describe('useListActions', () => {
    it('opens a list it made, on its own page', async () => {
        answerWith(() => new Response(JSON.stringify({ data: { id: 12 } }), { status: 201 }));

        expect(await useListActions().create('Weekend')).toBe(true);
        expect(sent).toEqual([{ url: '/ui.lists.store', method: 'POST', body: { title: 'Weekend' } }]);
        expect(visits).toEqual(['/users.lists.show/ana/12']);
    });

    it('moves one position to a place in the manual order', async () => {
        expect(await useListActions().moveItem(3, 40, () => 7)).toBe(true);
        expect(sent).toEqual([{ url: '/ui.lists.items.move/3/40', method: 'PUT', body: { position: 7 } }]);
    });

    it("sends one list's writes in turn, each read from the page the one before it left", async () => {
        const unregister = reloadAfterWrites(['items']);
        // Where the card stands as the page last read it; the reload after a move brings its new place.
        let at = 5;
        vi.spyOn(router, 'reload').mockImplementation(((options: { onFinish: () => void }) => {
            at = (sent.at(-1)?.body as { position: number }).position;
            options.onFinish();
        }) as never);
        const lists = useListActions();

        await Promise.all([lists.moveItem(3, 40, () => at + 1), lists.moveItem(3, 40, () => at + 1)]);
        unregister();

        expect(sent.map((request) => request.body)).toEqual([{ position: 6 }, { position: 7 }]);
    });

    it('sends nothing for a card the click before already took off the list', async () => {
        const unregister = reloadAfterWrites(['items']);
        let onList = true;
        vi.spyOn(router, 'reload').mockImplementation(((options: { onFinish: () => void }) => {
            onList = false;
            options.onFinish();
        }) as never);
        const lists = useListActions();
        const card = () => (onList ? 40 : null);

        expect(await Promise.all([lists.removeItem(3, card), lists.removeItem(3, card)])).toEqual([true, true]);
        unregister();

        expect(sent).toEqual([{ url: '/ui.lists.items.destroy/3/40', method: 'DELETE', body: undefined }]);
    });

    it('reads the list again after its details change', async () => {
        await useListActions().update(3, () => ({ title: 'Renamed', description: null, is_public: true }));
        await flushPromises();

        expect(reloads).toEqual([['list']]);
    });

    it("goes to the viewer's lists once a list is gone, without reading the gone list again", async () => {
        const unregister = reloadAfterWrites(['items', 'stats']);

        expect(await useListActions().destroy(3)).toBe(true);
        await flushPromises();
        unregister();

        expect(sent).toEqual([{ url: '/ui.lists.destroy/3', method: 'DELETE', body: undefined }]);
        expect(reloads).toEqual([]);
        expect(visits).toEqual(['/users.lists/ana']);
    });

    it('stays on a list the server refused to delete', async () => {
        vi.spyOn(toast, 'error').mockImplementation(() => 1);
        answerWith(() => new Response(JSON.stringify({ message: 'x' }), { status: 403 }));

        expect(await useListActions().destroy(3)).toBe(false);
        expect(visits).toEqual([]);
    });

    it('answers a refused move, so the order on screen can go back', async () => {
        const error = vi.spyOn(toast, 'error').mockImplementation(() => 1);
        answerWith(() => new Response(JSON.stringify({ message: 'x', errors: { list_ids: ['Not yours.'] } }), { status: 422 }));

        expect(await useListActions().reorder([2, 1])).toBe(false);
        expect(error).toHaveBeenCalledWith('Not yours.');
    });
});
