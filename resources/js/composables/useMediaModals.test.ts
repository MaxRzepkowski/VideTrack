import { confirm } from '@/composables/useConfirm';
import { useMediaModals } from '@/composables/useMediaModals';
import { mediaSummary } from '@/test/factories';
import { reloadProps, visitPage } from '@/test/page';
import { afterEach, describe, expect, it } from 'vitest';

afterEach(() => useMediaModals().close());

describe('useMediaModals', () => {
    it('opens the watched modal on the asked tab, for every caller at once', () => {
        const movie = mediaSummary();
        useMediaModals().openWatched(movie, 'dropped');

        const { modals } = useMediaModals();
        expect(modals.watched).toStrictEqual(movie);
        expect(modals.watchedTab).toBe('dropped');
    });

    it('opens on the watched tab unless told otherwise', () => {
        useMediaModals().openWatched(mediaSummary());

        expect(useMediaModals().modals.watchedTab).toBe('watched');
    });

    it('closes every modal together', () => {
        const actions = useMediaModals();
        actions.openRate(mediaSummary());
        actions.openLists(mediaSummary());
        actions.openCreatorLists({ kind: 'company', provider: 'igdb', ref: '2' }, 'B');

        actions.close();

        expect(Object.values(actions.modals).filter((value) => value !== null && typeof value === 'object')).toEqual([]);
    });
});

describe('the dialogs on another page', () => {
    it('closes the title dialogs when the page changes', () => {
        useMediaModals().openLists(mediaSummary());

        visitPage();

        expect(useMediaModals().modals.lists).toBeNull();
    });

    it('answers an open confirmation with no on navigation', async () => {
        const answer = confirm({ message: 'Delete this viewing?', confirmLabel: 'Delete' });

        visitPage();

        expect(await answer).toBe(false);
    });

    it('keeps them open over a reload of the page under them', () => {
        const movie = mediaSummary();
        useMediaModals().openLists(movie);

        reloadProps({ userLists: [] });

        expect(useMediaModals().modals.lists).toStrictEqual(movie);
    });
});
