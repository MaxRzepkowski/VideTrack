import ListsModal from '@/components/media/ListsModal.vue';
import { absorbUserStates } from '@/composables/useMediaActions';
import { useMediaModals } from '@/composables/useMediaModals';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { screen } from '@/test/dom';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { answerWith, landed, reloadAtOnce, sent } from '@/test/http';
import { setPageProps } from '@/test/page';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

const HEAT = mediaSummary({ type: 'movie', ref: '949', title: 'Heat' });

let wrapper: VueWrapper;

beforeEach(() => {
    useMediaTypes();
    reloadAtOnce();
    setPageProps({
        userLists: [
            { id: 4, title: 'Weekend', systemKey: null, itemCount: 2 },
            { id: 7, title: 'Classics', systemKey: null, itemCount: 9 },
        ],
    });
    absorbUserStates({ 'movie:949': userState({ listIds: [7] }) });
    wrapper = mount(ListsModal);
});

afterEach(() => {
    useMediaModals().close();
    wrapper.unmount();
});

async function open(): Promise<void> {
    useMediaModals().openLists(HEAT);
    await flushPromises();
}

const writes = () => sent.filter((request) => request.method === 'PUT' || request.method === 'POST');

describe('ListsModal', () => {
    it('names the title it adds to lists', async () => {
        await open();

        expect(screen().text()).toContain('Add to lists');
        expect(screen().text()).toContain('Heat');
    });

    it('puts the title on a list, keeping the lists it is already on', async () => {
        await open();

        const weekend = screen()
            .findAll('button')
            .find((button) => button.text().startsWith('Weekend'));

        if (weekend === undefined) {
            throw new Error('No "Weekend" list in the dialog.');
        }

        await weekend.trigger('click');
        await flushPromises();

        expect(writes()).toEqual([{ url: '/ui.media.lists.update/movie/949', method: 'PUT', body: { list_ids: [7, 4] } }]);
    });

    it('makes a new list and puts the title on it', async () => {
        answerWith((url) => (url.includes('lists.store') ? new Response(JSON.stringify({ data: { id: 12 } }), { status: 201 }) : landed()));
        await open();

        await screen().find('input').setValue('Rainy days');
        await screen().find('form').trigger('submit');
        await flushPromises();

        expect(writes()).toEqual([
            { url: '/ui.lists.store', method: 'POST', body: { title: 'Rainy days' } },
            { url: '/ui.media.lists.update/movie/949', method: 'PUT', body: { list_ids: [7, 12] } },
        ]);
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        setPageProps({
            userLists: [
                { id: 1, title: 'Backlog', systemKey: 'watchlist', itemCount: 40 },
                { id: 4, title: 'Weekend', systemKey: null, itemCount: 2 },
                { id: 7, title: 'Classics', systemKey: null, itemCount: 9 },
                { id: 8, title: 'Films to watch with the whole family on a rainy afternoon', systemKey: null, itemCount: 0 },
            ],
        });
        absorbUserStates({ 'movie:949': userState({ listIds: [1, 7] }) });
        await open();

        await expectAccessible(screen().get('[role="dialog"]'));
    });

    it('is closed until a title asks for it', () => {
        expect(screen().text()).not.toContain('Add to lists');
    });
});
