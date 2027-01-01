<script setup lang="ts">
import { viewingDate } from '@/lib/viewingDate';
import MetaLine from '@/components/MetaLine.vue';
import ProgressHint from '@/components/media/ProgressHint.vue';
import { useMediaActions } from '@/composables/useMediaActions';
import { useMediaModals } from '@/composables/useMediaModals';
import { countLabel } from '@/lib/counts';
import { formatNumber } from '@/lib/format';
import { backlogOf } from '@/lib/lists';
import { episodeShare, formatProgress, hasProgress, isPositionCounter, playActionLabels, timesFinished } from '@/lib/progress';
import { shownStatus, shownStatusVisual, STATUS_VISUALS } from '@/lib/status';
import { initialActionLabel } from '@/lib/statusWindowText';
import { usesIssues } from '@/lib/mediaTypes';
import type { SharedData } from '@/types';
import type { PlayLink } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import { usePage } from '@inertiajs/vue3';
import { Play } from '@lucide/vue';
import { trans, transChoice } from 'laravel-vue-i18n';
import { computed } from 'vue';

// THE status card — the single "watched / status" surface of a media page
// (the sticky actions panel below keeps rating / lists / favorites only).
// The first row reads like an action row: status label left, watched date or
// play count right, and a click opens the status modal on the matching tab.
// What differs per type is the middle: containers (shows, seasons) carry the
// episode progress bar and the "mark next" shortcut, progress types (games,
// books) the hour / position counter baked into the status line. Logging a
// session has no button of its own — the modal a title in progress opens
// already leads with it.
const props = withDefaults(
    defineProps<{
        media: MediaSummary;
        /** The title in the app the viewer plays in; none with the button off or a page without one. */
        playLink?: PlayLink | null;
    }>(),
    { playLink: null },
);

const { stateOf, isPlayable, markWatchedShortcut } = useMediaActions();
const { openWatched } = useMediaModals();

const page = usePage<SharedData>();

const state = stateOf(() => props.media);

const playLabel = computed(() =>
    props.playLink ? trans(props.playLink.wholeShow ? 'media.open_show_in_app' : 'media.play_in_app', { app: props.playLink.app }) : null,
);

// "Backlog" means the system watchlist specifically — membership in a custom
// list is a lists concern (the lists surface below), not a viewing status.
const onWatchlist = computed(() => {
    const watchlist = backlogOf(page.props.userLists);

    return watchlist !== undefined && state.value.listIds.includes(watchlist.id);
});

const issues = computed(() => usesIssues(props.media.type));
const container = computed(() => !isPlayable(props.media));
const withSessions = computed(() => hasProgress(props.media));

const sessionHours = computed(() => formatProgress(props.media, state.value.progress));
const playedHours = computed(() => formatProgress(props.media, state.value.playedAmount));
const droppedHours = computed(() => formatProgress(props.media, state.value.droppedAmount));

// Paused and dropped attempts keep their counter beside the status label;
// live progress uses the row's right-hand value instead.
const withHours = (label: string) => [label, sessionHours.value];

// Past the first cycle the status names the one on screen: the bar and the
// counter under it report THAT cycle, not the whole history.
const withCycle = (label: string) =>
    container.value && state.value.cycle > 1 ? [label, trans('media.cycle_number', { number: String(state.value.cycle) })] : [label];

// Which state shows is the one rule every surface reads (`shownStatus`); the
// words are this card's own.
const shown = computed(() => shownStatus(state.value, container.value));

const status = computed(() => {
    const look = shown.value === null ? null : { ...shownStatusVisual(shown.value), filled: true, plain: false };

    if (shown.value === 'dropped' && look) {
        // A season is normally dropped because its show is — the label says so
        // rather than letting the user wonder when they gave up on this one
        // season. Only when the status really came from the show: one the user
        // dropped himself reads plainly. The dropped attempt keeps showing the
        // hours sunk into it, held in `droppedAmount` (not the live
        // `progress` the others use).
        const label = state.value.statusInherited ? trans('media.dropped_with_the_show') : trans('common.dropped');

        return { label: [label, droppedHours.value], ...look };
    }

    if (shown.value === 'onHold' && look) {
        const label = state.value.statusInherited ? trans('media.on_hold_with_the_show') : trans('common.on_hold');

        return { label: withHours(label), ...look };
    }

    if (shown.value === 'inProgress' && look) {
        return { label: [isPositionCounter(props.media) ? trans('media.reading') : trans('media.playing')], ...look };
    }

    if (shown.value === 'watched' && look) {
        if (withSessions.value) {
            return { label: [trans('common.completed'), playedHours.value], ...look };
        }

        return { label: [container.value ? trans('common.completed') : playActionLabels(props.media).done], ...look };
    }

    if (shown.value === 'underWay' && look) {
        return { label: withCycle(trans('common.in_progress')), ...look };
    }

    if (onWatchlist.value) {
        return { label: [trans('common.backlog')], ...STATUS_VISUALS.backlog, filled: false, plain: false };
    }

    // Nothing yet: the row reads as the action it performs — green icon,
    // plain label like the inactive action rows around it. Only the wording
    // differs per type: a title with a counter leads with starting it, not
    // with declaring it finished.
    return { label: [initialActionLabel(props.media, state.value)], ...STATUS_VISUALS.watched, filled: false, plain: true };
});

// A row describing an existing state invites a different action than it
// shows — hovering reveals it (empty rows already read as their action).
const hoverLabel = computed(() => (status.value.plain ? null : trans('media.change_status')));

// The play count rides along with the status: a game completed once and now
// dropped (or on hold) still shows "1 play". A single completion with no
// status shows its date instead — a count next to a date would read as
// "twice on that day". Dropped is the exception: it surfaces WHEN it was
// dropped, and pairs the count with that date when completions also exist.
const statusValue = computed<(string | null)[]>(() => {
    const playable = isPlayable(props.media);
    const times = timesFinished(props.media, state.value);

    // A container counts finished cycles: "2×" is the fact a show watched twice
    // carries, and the dates of each cycle live in the modal.
    const count = playable
        ? times > 0 && (times > 1 || state.value.status !== null)
            ? countLabel(issues.value ? 'media.count_reading' : 'media.count_play', times)
            : null
        : times > 1
          ? trans('media.count', { count: formatNumber(times) })
          : null;

    // A live game or reading counter is the right-hand value of the status
    // row, matching the watched date layout instead of joining the label with
    // a hairline on the left.
    if (state.value.status === 'in_progress') {
        return sessionHours.value ? [sessionHours.value] : [];
    }

    if (state.value.status === 'dropped') {
        return [count, viewingDate(state.value.droppedAt)];
    }

    if (count) {
        return [count];
    }

    if (state.value.status !== null || !state.value.watched) {
        return [];
    }

    return [viewingDate(state.value.watchedAt)];
});

// ---- Containers: the episode progress bar (the "watch next" shortcut is
// its own block below — WatchNextPanel) ----

const progress = computed(() => episodeShare(state.value.watchedEpisodes ?? 0, state.value.airedEpisodes ?? 0));

function openStatusModal(): void {
    openWatched(props.media);
}

// Right-click is the card's shortcut too: it writes without the modal, for
// the titles `markWatchedShortcut` has a write for.
function markWatchedNow(): void {
    markWatchedShortcut(props.media);
}
</script>

<template>
    <div class="border-line-subtle bg-surface flex flex-col gap-2 rounded-2xl border p-2">
        <div class="flex items-stretch gap-2">
            <!-- No tooltip: the row spells its own label out, in full. The
                 counter has no pencil beside it — the status modal this row
                 opens edits it in place, so one door leads to one write. -->
            <button
                type="button"
                class="group flex min-w-0 flex-1 items-center gap-3 rounded-xl px-4 py-3.5 transition-colors duration-150"
                :class="status.filled ? '' : 'hover:bg-highlight/5'"
                :style="status.filled ? { backgroundColor: status.color } : undefined"
                @click="openStatusModal"
                @contextmenu.prevent="markWatchedNow"
            >
                <component
                    :is="status.icon"
                    class="size-6 shrink-0 transition-colors duration-150"
                    :style="status.filled ? undefined : { color: status.color }"
                    :class="status.filled ? 'text-surface-base' : ''"
                    :stroke-width="2.2"
                />
                <!-- The hover swap toggles `display` on these two, so the
                     hairline line stays INSIDE a plain span: MetaLine's root
                     carries `flex`, which fights `group-hover:hidden` for the
                     same property and would leave "Change status" unreachable. -->
                <span
                    class="min-w-0 flex-1 text-left text-base font-semibold transition-colors duration-150"
                    :class="[status.filled ? 'text-surface-base' : status.plain ? 'text-ink-muted' : '', hoverLabel ? 'group-hover:hidden' : '']"
                    :style="status.filled || status.plain ? undefined : { color: status.color }"
                >
                    <!-- A filled status turns the button into a bright slab,
                         so the rule has to darken instead of lighten. -->
                    <MetaLine :parts="status.label" :tone="status.filled ? 'accent' : 'surface'" />
                </span>
                <span
                    v-if="hoverLabel"
                    class="hidden min-w-0 flex-1 truncate text-left text-base font-semibold group-hover:block"
                    :class="status.filled ? 'text-surface-base' : 'text-ink-muted'"
                >
                    {{ hoverLabel }}
                </span>
                <span
                    v-if="statusValue.length"
                    class="shrink-0 text-sm font-bold whitespace-nowrap transition-colors duration-150"
                    :class="status.filled ? 'text-surface-base' : 'text-on-photo'"
                >
                    <MetaLine :parts="statusValue" :tone="status.filled ? 'accent' : 'surface'" />
                </span>
            </button>
            <a
                v-if="playLink"
                v-tooltip="playLabel"
                :href="playLink.url"
                :aria-label="playLabel ?? undefined"
                :target="playLink.opensBeside ? '_blank' : undefined"
                :rel="playLink.opensBeside ? 'noopener' : undefined"
                class="bg-highlight/5 hover:bg-highlight/10 flex shrink-0 items-center justify-center rounded-xl px-4 transition-colors duration-150"
            >
                <Play class="text-ink size-6" :stroke-width="2.2" />
            </a>
        </div>

        <!-- Containers: the episode progress bar, from the first episode or
             from the start of a new cycle (0 of N). On a season page the counters
             are the season's own, so the hint counts what this page is about
             and nothing else. -->
        <div v-if="container && ((state.watchedEpisodes ?? 0) > 0 || shown === 'underWay')" class="pt-1 pb-1.5">
            <ProgressHint :progress="state" :issues="issues" class="flex flex-col gap-2">
                <div class="bg-line h-1.5 overflow-hidden rounded-full">
                    <div class="bg-brand h-full rounded-full transition-[width] duration-300" :style="{ width: `${progress}%` }"></div>
                </div>
                <div class="text-ink-muted text-sm font-semibold">
                    {{
                        transChoice(issues ? 'media.issues_read' : 'common.current_of_total_episodes_watched', state.airedEpisodes ?? 0, {
                            current: formatNumber(state.watchedEpisodes ?? 0),
                            total: formatNumber(state.airedEpisodes ?? 0),
                        })
                    }}
                </div>
            </ProgressHint>
        </div>
    </div>
</template>
