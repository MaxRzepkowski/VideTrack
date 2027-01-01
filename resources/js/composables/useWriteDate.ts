import { localDateTimeInput, localTimeInput, type LocalTimeInput } from '@/lib/localTime';
import { recordedMoment, type WindowStep } from '@/lib/statusWindow';
import { canUseReleaseDate, watchedAtChoice, type WhenMode } from '@/lib/watchedModal';
import type { UserMediaState } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import { computed, ref, watch } from 'vue';

/** When the status window's action happened, as its right side picks it. */
export function useWriteDate(view: () => WindowStep, media: () => MediaSummary | null, state: () => UserMediaState | null) {
    const mode = ref<WhenMode>('now');
    const customDate = ref<LocalTimeInput>({ local: '' });

    function startFromNow(): void {
        mode.value = 'now';
        customDate.value = { local: localDateTimeInput() };
    }

    /** An original date belongs to its step, and everything an entry being corrected was dated with belongs to that entry. */
    watch(view, (step, previous) => {
        if (step.name === 'edit') {
            const at = step.play.watchedAt;

            mode.value = at === null ? 'unknown' : 'recorded';
            customDate.value = at === null ? { local: localDateTimeInput() } : localTimeInput(new Date(at));
        } else if (previous?.name === 'edit') {
            startFromNow();
        } else if (mode.value === 'recorded') {
            mode.value = 'now';
        }
    });

    const recordedAt = computed(() => {
        const current = media();
        const shown = state();

        return current && shown ? recordedMoment(view(), current, shown) : null;
    });

    /** The moment the action's side picked; null while the picked date is not a date. */
    const pickedMoment = computed(() => watchedAtChoice(mode.value, customDate.value.local, recordedAt.value, customDate.value.occurrence));

    const releaseUnavailable = computed(() => {
        const current = media();

        return current !== null && !canUseReleaseDate(current);
    });

    return { mode, customDate, recordedAt, pickedMoment, releaseUnavailable, startFromNow };
}
