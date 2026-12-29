import { usePlayHistory } from '@/composables/usePlayHistory';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { nth } from '@/test/lists';
import type { MediaSummary } from '@/types/media';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick, ref } from 'vue';
import { toast } from 'vue-sonner';

const answers: { url: string; resolve: (response: Response) => void; reject: (error: unknown) => void }[] = [];

vi.mock('@/lib/http', async (actual) => ({
    ...(await actual<typeof import('@/lib/http')>()),
    jsonFetch: (url: string) => new Promise<Response>((resolve, reject) => answers.push({ url, resolve, reject })),
}));

beforeEach(() => useMediaTypes());

afterEach(() => {
    answers.length = 0;
    vi.restoreAllMocks();
});

const movie = mediaSummary({ type: 'movie', ref: 'm1' });
const play = { id: 7, watchedAt: '2026-10-01T20:00:00Z', outcome: 'completed' as const, amount: null, cycle: 1 };
const watched = userState({ watched: true, watchedAt: play.watchedAt, plays: 1 });

function answer(index: number, status: number, data: unknown = []): Promise<void> {
    nth(answers, index).resolve(new Response(JSON.stringify({ data }), { status }));

    return new Promise((resolve) => setTimeout(resolve));
}

describe('reading the history', () => {
    it.each(['show', 'comic'])('drops the superseded cycle list when %s starts another cycle with the same number', async (type) => {
        const title = mediaSummary({ type });
        const state = ref(userState({ cycle: 2, cycleId: 29 }));
        const { cycles } = usePlayHistory(
            () => title,
            () => state.value,
        );
        state.value = userState({ cycle: 2, cycleId: 30 });
        await nextTick();
        await answer(1, 200, [{ number: 2, cycleId: 30 }]);
        await answer(0, 200, [{ number: 2, cycleId: 29 }]);
        expect(cycles.value).toEqual([{ number: 2, cycleId: 30 }]);
        state.value = userState({ cycle: 1 });
        await nextTick();
        expect(cycles.value).toEqual([]);
    });

    it("lists a film's plays and a restarted show's cycles", async () => {
        const { plays } = usePlayHistory(
            () => movie,
            () => watched,
        );
        const show = mediaSummary({ type: 'show', ref: 's1' });
        const { cycles } = usePlayHistory(
            () => show,
            () => userState({ cycle: 2 }),
        );

        expect(answers.map((call) => call.url)).toEqual(['/ui.media.plays.index/movie/m1', '/ui.media.cycles.index/show/s1']);

        await answer(0, 200, [play]);
        await answer(1, 200, [{ number: 1 }]);

        expect(plays.value).toEqual([play]);
        expect(cycles.value).toEqual([{ number: 1 }]);
    });

    it('retries a failed history read before offering to change the completion', async () => {
        const error = vi.spyOn(toast, 'error').mockReturnValue(1);
        const { plays, changeStep } = usePlayHistory(
            () => movie,
            () => watched,
        );

        await answer(0, 500);
        const offline = changeStep();

        nth(answers, 1).reject(new TypeError('Failed to fetch'));
        expect(await offline).toBeNull();

        expect(error).toHaveBeenCalledTimes(2);
        expect(plays.value).toEqual([]);

        const retry = changeStep();
        await answer(2, 200, [play]);
        expect(await retry).toEqual({ name: 'change', completion: play });
    });

    it('waits for the newest read of the same title and ignores a late answer', async () => {
        const { loadPlays, changeStep, waitingForCompletion } = usePlayHistory(
            () => movie,
            () => watched,
        );
        const loading = loadPlays();

        expect(waitingForCompletion.value).toBe(true);
        expect(await changeStep()).toBeNull();
        await answer(1, 200, [play]);
        await loading;
        await answer(0, 200, [{ ...play, id: 3 }]);

        expect(waitingForCompletion.value).toBe(false);
        expect(await changeStep()).toEqual({ name: 'change', completion: play });
    });

    it('drops an answer that lands after the modal moved on to another title', async () => {
        const current = ref<MediaSummary | null>(movie);
        const { plays } = usePlayHistory(
            () => current.value,
            () => watched,
        );

        current.value = mediaSummary({ type: 'movie', ref: 'm2' });
        await nextTick();
        await answer(0, 200, [play]);

        expect(plays.value).toEqual([]);
    });

    it('reads nothing with no title open', async () => {
        const { loadPlays } = usePlayHistory(
            () => null,
            () => null,
        );

        await loadPlays();

        expect(answers).toHaveLength(0);
    });
});
