import { isLostAnswer, reportFailure } from '@/lib/failures';
import { jsonFetch, readData } from '@/lib/http';
import { isPlayable } from '@/lib/mediaTypes';
import { changesCompletion, visibleCompletion, windowKind, type WindowStep } from '@/lib/statusWindow';
import type { UserMediaState, WatchCycleSummary } from '@/types/generated';
import type { MediaSummary, PlayEntry } from '@/types/media';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';

/**
 * A playable title lists its entries. A show started over lists its cycles.
 * Every new read supersedes the last one, even if the same title reopened.
 */
export function usePlayHistory(media: () => MediaSummary | null, state: () => UserMediaState | null) {
    const plays = ref<PlayEntry[]>([]);
    const cycles = ref<WatchCycleSummary[]>([]);
    const loading = ref(false);
    const failed = ref(false);
    let request = 0;

    async function read<T>(name: string, entries: { value: T[] }): Promise<boolean> {
        const current = media();

        if (!current) {
            return false;
        }

        const id = ++request;
        loading.value = true;

        try {
            const response = await jsonFetch(route(name, { type: current.type, ref: current.ref }));
            const data = response.ok ? await readData<T[]>(response) : null;

            if (id === request && Array.isArray(data)) {
                entries.value = data;
                failed.value = false;

                return true;
            }
        } catch (error) {
            if (!isLostAnswer(error)) {
                throw error;
            }
        } finally {
            if (id === request) {
                loading.value = false;
            }
        }

        if (id === request) {
            failed.value = true;
            reportFailure();
        }

        return false;
    }

    const loadPlays = () => read('ui.media.plays.index', plays);

    // A replacement cycle can reuse the displayed number with a different history.
    watch(
        [media, () => state()?.status, () => state()?.cycle, () => state()?.cycleId],
        ([opened, , cycle, id], [previous, , oldCycle, oldId]) => {
            const changed = opened !== previous || cycle !== oldCycle || id !== oldId;
            if (changed) {
                ++request;
                plays.value = [];
                cycles.value = [];
                failed.value = false;
                loading.value = false;
            }

            if (opened && isPlayable(opened)) {
                void loadPlays();
            } else if (opened && changed && windowKind(opened) === 'series' && (cycle ?? 1) > 1) {
                void read('ui.media.cycles.index', cycles);
            }
        },
        { immediate: true },
    );

    const changingCompletion = computed(() => {
        const current = media();
        const shown = state();

        return current !== null && shown !== null && changesCompletion(current, shown);
    });

    const waitingForCompletion = computed(() => changingCompletion.value && loading.value);

    /** Pin the completion as the status list opens, before a confirmation or a dated step. */
    async function changeStep(): Promise<WindowStep | null> {
        const shown = state();

        if (!changingCompletion.value || !shown) {
            return { name: 'change' };
        }

        if (loading.value || (failed.value && !(await loadPlays()))) {
            return null;
        }

        const completion = visibleCompletion(shown, plays.value);

        if (!completion || shown !== state()) {
            reportFailure(trans('media.history_changed_reload'));

            return null;
        }

        return { name: 'change', completion };
    }

    /** A status list opened on an ongoing attempt cannot later act on a completion without an id. */
    function canChange(completion?: PlayEntry): boolean {
        if (changingCompletion.value === Boolean(completion)) {
            return true;
        }

        reportFailure(trans('media.history_changed_reload'));

        return false;
    }

    return { plays, cycles, loadPlays, waitingForCompletion, changeStep, canChange };
}
