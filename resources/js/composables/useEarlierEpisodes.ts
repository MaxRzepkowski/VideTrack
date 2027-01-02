import { isLostAnswer } from '@/lib/failures';
import { jsonFetch, readData } from '@/lib/http';
import { usesIssues } from '@/lib/mediaTypes';
import { windowKind } from '@/lib/statusWindow';
import type { EarlierRun } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import { ref, watch } from 'vue';

/**
 * The episodes before the one the window is about to mark, offered by the
 * server while the show has no history, and whether the user wants them marked
 * along with it. Asked only about an episode (`media` is null while there is
 * nothing to mark; an issue of a comic asks on its own), and off again with
 * each one: marking a single episode must never take more by habit.
 *
 * Without an answer the offer simply does not show. Marking the episode
 * itself does not depend on it, so there is nothing to report.
 */
export function useEarlierEpisodes(media: () => MediaSummary | null) {
    const earlier = ref<EarlierRun | null>(null);
    const withEarlier = ref(false);
    let request = 0;

    async function read(episode: MediaSummary, id: number): Promise<void> {
        try {
            const response = await jsonFetch(route('ui.media.plays.earlier', { type: episode.type, ref: episode.ref }));
            const run = response.ok ? await readData<EarlierRun | null>(response) : null;

            if (id === request) {
                earlier.value = run;
            }
        } catch (error) {
            if (!isLostAnswer(error)) {
                throw error;
            }
        }
    }

    watch(
        media,
        (current) => {
            const id = ++request;
            earlier.value = null;
            withEarlier.value = false;

            if (current && windowKind(current) === 'episode' && !usesIssues(current.type)) {
                void read(current, id);
            }
        },
        { immediate: true },
    );

    return { earlier, withEarlier };
}
