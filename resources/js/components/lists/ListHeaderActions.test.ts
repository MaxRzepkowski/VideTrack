import ListHeaderActions from '@/components/lists/ListHeaderActions.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { answerConfirm } from '@/test/confirm';
import { buttonNamed, buttonTexts, screen } from '@/test/dom';
import { listDetails, listItemEntry, mediaSummary } from '@/test/factories';
import { setPageProps } from '@/test/page';
import type { FollowMode } from '@/types/generated';
import type { ListDetailsData, ListItemEntry } from '@/types/media';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const followCollection = vi.fn<(provider: string, ref: string, mode: FollowMode | null, reload: string[]) => Promise<boolean>>(() =>
    Promise.resolve(true),
);

vi.mock('@/composables/useCreatorActions', () => ({
    useCreatorActions: () => ({ followCollection }),
}));

const listWrites = {
    update: vi.fn<(list: number, fields: unknown) => Promise<boolean>>(() => Promise.resolve(true)),
    duplicate: vi.fn<(list: number) => Promise<boolean>>(() => Promise.resolve(true)),
    destroy: vi.fn<(list: number) => Promise<boolean>>(() => Promise.resolve(true)),
};

vi.mock('@/composables/useListActions', () => ({ useListActions: () => listWrites }));

vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

// The menu as plain markup: what is in it, not how reka-ui opens it.
const menuStubs = {
    DropdownMenu: { template: '<div><slot /></div>' },
    DropdownMenuTrigger: { template: '<div><slot /></div>' },
    DropdownMenuContent: { template: '<div><slot /></div>' },
    DropdownMenuSeparator: true,
    DropdownMenuItem: { template: '<button type="button" role="menuitem"><slot /></button>' },
};

const collectionList = (followMode: FollowMode | null): ListDetailsData =>
    listDetails({
        title: 'The Lord of the Rings Collection',
        displayTitle: 'The Lord of the Rings Collection',
        collection: { provider: 'tmdb', ref: '119' },
        isPublic: true,
        owner: null,
        isOwner: false,
        canDelete: false,
        followMode,
    });

function bell(followMode: FollowMode | null) {
    const wrapper = mount(ListHeaderActions, {
        props: { list: collectionList(followMode), itemCount: 3, editing: false, positions: [] },
    });

    return wrapper.findAll('button').find((button) => button.attributes('aria-pressed') !== undefined);
}

beforeEach(() => {
    followCollection.mockClear();
    Object.values(listWrites).forEach((write) => write.mockClear());
    setPageProps({});
});

describe('the collection bell', () => {
    it('walks off → following → off, like a title the user follows by hand', async () => {
        await bell(null)?.trigger('click');
        await flushPromises();
        expect(followCollection).toHaveBeenLastCalledWith('tmdb', '119', 'follow', ['list']);

        await bell('follow')?.trigger('click');
        await flushPromises();
        expect(followCollection).toHaveBeenLastCalledWith('tmdb', '119', null, ['list']);
    });

    it('takes a muted bell back to off', async () => {
        await bell('mute')?.trigger('click');
        await flushPromises();
        expect(followCollection).toHaveBeenLastCalledWith('tmdb', '119', null, ['list']);
    });
});

describe('the list menu', () => {
    const position = (title: string, year: number, ref: string, imdbId: string, mediaItemId: number): ListItemEntry =>
        listItemEntry({ id: mediaItemId, addedAt: null, mediaItemId, imdbId, media: mediaSummary({ title, year, ref }) });

    function openMenu(
        positions = [position('The Fellowship of the Ring', 2001, '120', 'tt0120737', 8), position('The Two Towers', 2002, '121', 'tt0167261', 9)],
    ) {
        return mount(ListHeaderActions, {
            props: { list: collectionList(null), itemCount: 3, editing: false, positions },
            global: { stubs: menuStubs },
        });
    }

    function menuItem(wrapper: ReturnType<typeof openMenu>, label: string) {
        return wrapper.findAll('[role="menuitem"]').find((item) => item.text() === label);
    }

    it('downloads what the list shows, a title per line, named after the list', async () => {
        const blobs: Blob[] = [];
        const names: string[] = [];
        vi.spyOn(URL, 'createObjectURL').mockImplementation((blob) => {
            blobs.push(blob as Blob);

            return 'blob:list';
        });
        vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined);
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
            names.push(this.download);
        });

        await menuItem(openMenu(), 'Download as .txt')?.trigger('click');

        expect(names).toEqual(['The Lord of the Rings Collection.txt']);
        expect(await blobs[0]?.text()).toBe('The Fellowship of the Ring (2001)\nThe Two Towers (2002)\n');
        expect(blobs[0]?.type).toBe('text/plain;charset=utf-8');

        vi.restoreAllMocks();
    });

    it('downloads the same positions as a spreadsheet, with their ids', async () => {
        const blobs: Blob[] = [];
        const names: string[] = [];
        vi.spyOn(URL, 'createObjectURL').mockImplementation((blob) => {
            blobs.push(blob as Blob);

            return 'blob:list';
        });
        vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined);
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
            names.push(this.download);
        });

        await menuItem(openMenu(), 'Download as .csv')?.trigger('click');

        expect(names).toEqual(['The Lord of the Rings Collection.csv']);
        expect((await blobs[0]?.text())?.split('\r\n').slice(1, 3)).toEqual([
            'The Fellowship of the Ring,2001,movie,tmdb,120,tt0120737,8',
            'The Two Towers,2002,movie,tmdb,121,tt0167261,9',
        ]);
        expect(blobs[0]?.type).toBe('text/csv;charset=utf-8');

        vi.restoreAllMocks();
    });

    it('is not offered when the list shows nothing', async () => {
        const wrapper = openMenu([]);

        expect(menuItem(wrapper, 'Duplicate list')).toBeDefined();
        expect(menuItem(wrapper, 'Download as .txt')).toBeUndefined();
        expect(menuItem(wrapper, 'Download as .csv')).toBeUndefined();
    });

    it("leaves a collection's refresh to its details window", () => {
        const wrapper = openMenu();

        expect(menuItem(wrapper, 'Duplicate list')).toBeDefined();
        expect(menuItem(wrapper, 'Refresh from provider')).toBeUndefined();
    });
});

describe("the owner's menu", () => {
    const ownList = (overrides: Partial<ListDetailsData> = {}): ListDetailsData =>
        listDetails({ description: 'Films for a slow Sunday', ...overrides });

    let mounted: ReturnType<typeof mount> | null = null;

    afterEach(() => {
        mounted?.unmount();
        mounted = null;
    });

    function actions(list: ListDetailsData = ownList(), itemCount = 3) {
        mounted = mount(ListHeaderActions, {
            props: { list, itemCount, editing: false, positions: [] },
            global: { stubs: menuStubs },
            attachTo: document.body,
        });

        return mounted;
    }

    const press = (wrapper: ReturnType<typeof actions>, label: string) => buttonNamed(wrapper, label).trigger('click');

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        mounted = mount(ListHeaderActions, {
            props: { list: ownList(), itemCount: 3, editing: false, positions: [listItemEntry()] },
            attachTo: document.body,
        });
        await expectAccessible(mounted);

        await mounted.get('[aria-haspopup="menu"]').trigger('keydown', { key: 'Enter' });
        await flushPromises();
        await expectAccessible(screen().get('[role="menu"]'));

        const edit = screen()
            .findAll('[role="menuitem"]')
            .find((item) => item.text() === 'Edit details');

        if (edit === undefined) {
            throw new Error('No "Edit details" in the menu.');
        }

        await edit.trigger('click');
        await flushPromises();
        await expectAccessible(screen().get('[role="dialog"]'));
    });

    it('makes a private list public, keeping its name and line', async () => {
        await press(actions(), 'Make public');

        expect(listWrites.update).toHaveBeenCalledWith(12, { title: 'Weekend', description: 'Films for a slow Sunday', is_public: true });
    });

    it('saves edited details, an emptied line as none', async () => {
        const wrapper = actions();
        await press(wrapper, 'Edit details');
        await flushPromises();

        expect((screen().find('#list-title').element as HTMLInputElement).value).toBe('Weekend');

        await screen().find('#list-title').setValue('Sunday films');
        await screen().find('#list-description').setValue('');
        await screen().find('form').trigger('submit');
        await flushPromises();

        expect(listWrites.update).toHaveBeenCalledWith(12, { title: 'Sunday films', description: null, is_public: false });
    });

    it('cannot save details without a name', async () => {
        const wrapper = actions();
        await press(wrapper, 'Edit details');
        await flushPromises();

        await screen().find('#list-title').setValue('  ');

        expect(screen().find('form button[type="submit"]').attributes('disabled')).toBeDefined();
    });

    it('deletes the list only once confirmed, naming it and how much goes with it', async () => {
        answerConfirm.mockResolvedValueOnce(false);
        const wrapper = actions();

        await press(wrapper, 'Delete list');
        await flushPromises();

        expect(answerConfirm).toHaveBeenCalledWith(
            expect.objectContaining({ message: 'This will permanently delete “Weekend” and all its items (3). This cannot be undone.' }),
        );
        expect(listWrites.destroy).not.toHaveBeenCalled();

        await press(wrapper, 'Delete list');
        await flushPromises();

        expect(listWrites.destroy).toHaveBeenCalledWith(12);
    });

    it('lets anyone duplicate a list, and only its owner change it', () => {
        const others = buttonTexts(actions(ownList({ isOwner: false, canDelete: false })));

        expect(others).toContain('Duplicate list');
        expect(others).not.toContain('Edit list');
        expect(others).not.toContain('Edit details');
        expect(others).not.toContain('Make public');
        expect(others).not.toContain('Delete list');
    });

    it('keeps the name of the backlog, while letting it be arranged and shown to others', () => {
        const backlog = buttonTexts(actions(ownList({ systemKey: 'watchlist', canDelete: false })));

        expect(backlog).not.toContain('Edit details');
        expect(backlog).toContain('Edit list');
        expect(backlog).toContain('Make public');
    });

    it('offers no arranging of a list with nothing in it', () => {
        const empty = buttonTexts(actions(ownList(), 0));

        expect(empty).not.toContain('Edit list');
        expect(empty).toContain('Edit details');
    });
});
