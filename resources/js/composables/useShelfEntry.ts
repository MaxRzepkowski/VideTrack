import { useCardBusy } from '@/composables/useMediaActions';
import type { MediaSummary } from '@/types/media';
import { shallowRef, watchEffect, type ShallowRef } from 'vue';

/**
 * Reloading the shelf can deliver a new part before the previous part's write
 * indicator lifts. Switch the artwork, links and actions together when it does.
 */
export function useShelfEntry<T>(source: () => T, target: (entry: T) => MediaSummary): ShallowRef<T> {
    const busy = useCardBusy(() => target(source()));
    const entry = shallowRef(source());

    watchEffect(() => {
        if (!busy.value) entry.value = source();
    });

    return entry;
}
