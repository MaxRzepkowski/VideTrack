import { absorbUserStates, stateKey } from '@/composables/useMediaActions';
import { pageLocale, signedInUser } from '@/lib/pageContext';
import { rememberReading, restoredReadings } from '@/stores/historyReturn';
import type { SharedData } from '@/types';
import type { MediaPosition, MediaSummary, PlayingEntry, UserStatesMap } from '@/types/media';
import { usePage } from '@inertiajs/vue3';
import { computed, toRaw, watch } from 'vue';

type Cover = Pick<MediaSummary, 'type' | 'ref' | 'posterPath' | 'releaseDate'>;

/**
 * A visit to an issue can change the next available number or reveal its
 * cover. Retain the server's reading preview before Back paints the shelf.
 */
export function useIssueCovers(issues: () => Cover[]): void {
    const viewer = signedInUser().id;
    const page = usePage<
        SharedData & { comic?: MediaPosition; playing?: PlayingEntry[]; readingEntry?: PlayingEntry | null; userStates?: UserStatesMap }
    >();

    watch(
        () => page.props,
        ({ playing, auth }, previous) => {
            if (!playing || auth.user?.id !== viewer) return;

            if (!previous.comic) return;
            const series = stateKey(previous.comic);
            const entry = playing.find(({ media }) => stateKey(media) === series);
            const preview = previous.readingEntry;
            if (preview !== undefined && (preview || entry || restoredReadings(viewer)[series])) {
                const states: UserStatesMap = {};
                const keys = preview?.nextPart ? [series, stateKey(preview.nextPart)] : [series];
                for (const key of keys) {
                    const state = previous.userStates?.[key];
                    if (state) states[key] = toRaw(state);
                }
                const part = preview?.nextPart;
                const poster = part && issues().find((card) => stateKey(card) === stateKey(part))?.posterPath;
                const fresh = preview && part && poster ? { ...toRaw(preview), nextPart: { ...toRaw(part), posterPath: poster } } : toRaw(preview);
                rememberReading(viewer, series, fresh, states);
            }
        },
        { flush: 'sync' },
    );
}

/** Only the restored snapshot needs the previews. A fresh shelf after a write wins outright. */
export function useReadingShelf(source: () => PlayingEntry[]) {
    const initial = source();
    const viewer = signedInUser();
    const readings = restoredReadings(viewer.id);
    if (!Object.keys(readings).length) return computed(source);

    // Replacing an existing map value keeps its place. A stable sort
    // preserves the server's order when activity and the chosen key tie.
    const bySeries = new Map(initial.map((entry) => [stateKey(entry.media), entry]));
    for (const [key, { entry, states }] of Object.entries(readings)) {
        absorbUserStates(states);
        if (entry) bySeries.set(key, entry);
        else bySeries.delete(key);
    }
    const order = viewer.preferences.up_next_sort;
    const entries = [...bySeries.values()].sort((entry, other) => {
        const rank =
            order === 'remaining'
                ? (entry.remainingShare ?? Infinity) - (other.remainingShare ?? Infinity)
                : order === 'released'
                  ? ((other.nextPart ?? other.media).releaseDate ?? '').localeCompare((entry.nextPart ?? entry.media).releaseDate ?? '')
                  : order === 'title'
                    ? entry.media.title.localeCompare(other.media.title, pageLocale(), { numeric: true, sensitivity: 'accent' })
                    : 0;
        return rank || (other.at ?? '').localeCompare(entry.at ?? '');
    });

    return computed(() => (source() === initial ? entries : source()));
}
