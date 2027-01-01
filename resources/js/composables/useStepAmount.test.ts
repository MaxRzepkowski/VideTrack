import { useStepAmount } from '@/composables/useStepAmount';
import type { WindowStep } from '@/lib/statusWindow';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import type { MediaSummary } from '@/types/media';
import { beforeEach, describe, expect, it } from 'vitest';
import { nextTick, ref } from 'vue';

beforeEach(() => useMediaTypes());

const played = { id: 7, watchedAt: null, outcome: 'completed' as const, amount: 600, cycle: 1, source: null };

function field(media: MediaSummary, step: WindowStep = { name: 'main' }) {
    const view = ref<WindowStep>(step);
    const counting = useStepAmount(
        () => view.value,
        () => media,
        () => userState({ progress: 120 }),
    );
    counting.fillAmount();

    return { view, ...counting };
}

describe('useStepAmount', () => {
    it('fills the field from the entry its step corrects', async () => {
        const { view, amount, entered } = field(mediaSummary({ type: 'game' }));

        view.value = { name: 'edit', play: played };
        await nextTick();

        expect(amount.value).toBe('10');
        expect(entered.value).toBe(600);
    });

    it('takes zero for a position, and for nothing in a session being added', () => {
        const game = field(mediaSummary({ type: 'game' }));
        game.amount.value = 0;
        expect(game.adding.value).toBe(true);
        expect(game.counted.value).toBeNull();

        const book = field(mediaSummary({ type: 'book' }));
        book.amount.value = 0;
        expect(book.adding.value).toBe(false);
        expect(book.counted.value).toBe(0);
    });

    it('counts nothing for a film', () => {
        const film = field(mediaSummary({ type: 'movie' }));
        film.amount.value = '5';

        expect(film.withProgress.value).toBe(false);
        expect(film.entered.value).toBeNull();
    });
});
