import { useEarlierEpisodes } from '@/composables/useEarlierEpisodes';
import { episodePointer, mediaSummary, useMediaTypes } from '@/test/factories';
import { nth } from '@/test/lists';
import type { MediaSummary } from '@/types/media';
import { flushPromises } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick, shallowRef } from 'vue';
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

const episode = (ref: string) => mediaSummary({ type: 'episode', ref });
const run = (count: number) => ({ count, first: episodePointer(), last: episodePointer() });
const respond = (index: number, data: unknown, status = 200) => {
    nth(answers, index).resolve(new Response(JSON.stringify({ data }), { status }));

    return flushPromises();
};

describe('the episodes waiting before one', () => {
    it('start over with another episode, and an answer for the one before it is dropped', async () => {
        const media = shallowRef<MediaSummary | null>(episode('1:1:5'));
        const { earlier, withEarlier } = useEarlierEpisodes(() => media.value);
        withEarlier.value = true;

        media.value = episode('1:1:9');
        await nextTick();
        expect(withEarlier.value).toBe(false);

        await respond(1, run(8));
        await respond(0, run(4));
        expect(earlier.value?.count).toBe(8);

        media.value = null;
        await nextTick();
        expect(earlier.value).toBeNull();
        expect(answers).toHaveLength(2);
    });

    it('offer nothing when the server cannot say, without a word about it', async () => {
        const failure = vi.spyOn(toast, 'error');
        const media = shallowRef<MediaSummary | null>(episode('1:1:5'));
        const { earlier } = useEarlierEpisodes(() => media.value);
        await respond(0, null, 502);

        media.value = episode('1:1:6');
        await nextTick();
        nth(answers, 1).reject(new TypeError('Failed to fetch'));
        await flushPromises();

        expect(earlier.value).toBeNull();
        expect(failure).not.toHaveBeenCalled();
    });
});
