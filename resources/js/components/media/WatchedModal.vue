<script setup lang="ts">
import Hairline from '@/components/Hairline.vue';
import EpisodeProgress from '@/components/media/watched/EpisodeProgress.vue';
import StatusAction from '@/components/media/watched/StatusAction.vue';
import StatusRows from '@/components/media/watched/StatusRows.vue';
import WatchedCounter from '@/components/media/watched/WatchedCounter.vue';
import WatchedCycles from '@/components/media/watched/WatchedCycles.vue';
import WatchedHistory from '@/components/media/watched/WatchedHistory.vue';
import MetaLine from '@/components/MetaLine.vue';
import AppModal from '@/components/modal/AppModal.vue';
import { confirm } from '@/composables/useConfirm';
import { shownState, stateKey, useMediaActions } from '@/composables/useMediaActions';
import { useMediaModals } from '@/composables/useMediaModals';
import { usePlayHistory } from '@/composables/usePlayHistory';
import { countLabel } from '@/lib/counts';
import { localDateTimeInput } from '@/lib/format';
import { hasProgress, parseDecimal, playActionLabels, positionText, progressFromInput, progressToInput } from '@/lib/progress';
import {
    choiceStatus,
    fieldAmount,
    recordedMoment,
    primaryAction,
    removesCompletion,
    stepOf,
    unmarkCount,
    windowKind,
    type StatusChoice,
    type WindowRow,
    type WindowStep,
} from '@/lib/statusWindow';
import { attemptItems, choiceItems, rowItems, stepTitle } from '@/lib/statusWindowItems';
import { addLabel, attemptText, completionRemovalWarning, rowText } from '@/lib/statusWindowText';
import { nextEpisodeAction, sessionLabel, statusCaption, statusFacts, watchedAtChoice, type ActionTone, type WhenMode } from '@/lib/watchedModal';
import type { AttemptStatus } from '@/types/generated';
import type { WatchedAtChoice } from '@/types/media';
import type { LucideIcon } from '@lucide/vue';
import { ArrowLeft, Ban, Check, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';

// THE status window: one surface for everything that writes the user's
// relationship with a title, built around one model on every type. Changing
// the status changes the CURRENT attempt; adding one opens a NEW attempt
// beside the history. The window leads with the natural next thing to do (a
// session, a page, the next episode), the statuses and the tools stand under
// it as rows, and a row that needs more (a date, a count, a list to choose
// from) opens a view of its own with a way back. What it offers is decided
// in `statusWindow`, how it is worded in `statusWindowText`; this draws it.
const { modals, close } = useMediaModals();
const { isPlayable, markWatched, markNextEpisodeWatched, unmarkWatched, startOver, logProgress, setStatus, discardProgress } = useMediaActions();

const media = computed(() => modals.watched);
const state = computed(() => (media.value ? shownState(stateKey(media.value)) : null));

const views = ref<WindowStep[]>([{ name: 'main' }]);
const view = computed<WindowStep>(() => views.value[views.value.length - 1] ?? { name: 'main' });
const isStep = computed(() => view.value.name !== 'main');

const mode = ref<WhenMode>('now');
const customDate = ref('');

// The amount model holds the INPUT unit (hours / pages) and converts on
// submit; it holds a number once edited (type="number" inputs auto-apply .number).
const amount = ref<string | number>('');

const unfolded = ref<WindowRow | null>(null);

const { plays, cycles, loadPlays, loadCycles, clear: clearHistory } = usePlayHistory(() => media.value);

const withProgress = computed(() => media.value !== null && hasProgress(media.value));
const position = computed(() => (media.value ? positionText(media.value) : null));
const primaryKind = computed(() => (media.value && state.value ? primaryAction(media.value, state.value) : null));

const show = (next: WindowStep): void => void views.value.push(next);
const back = (): void => void views.value.pop();

/** Each view fills the count field from its own source ({@see fieldAmount}); an original date belongs to its step. */
function enterView(): void {
    const current = media.value;

    mode.value = mode.value === 'recorded' ? 'now' : mode.value;

    if (current && state.value && hasProgress(current)) {
        amount.value = progressToInput(current, fieldAmount(view.value, current, state.value));
    }
}

watch(view, enterView);

// At once as well: the modal mounts the first time it is asked for, already open.
watch(
    media,
    (opened) => {
        if (!opened || !state.value) {
            return;
        }

        views.value = [{ name: 'main' }];
        mode.value = 'now';
        customDate.value = localDateTimeInput();
        unfolded.value = null;
        clearHistory();
        enterView();

        if (isPlayable(opened)) {
            void loadPlays();
        }

        // Only a show that has already been started over has cycles worth
        // fetching: without a reset there is exactly one.
        if (windowKind(opened) === 'series' && state.value.cycle > 1) {
            void loadCycles();
        }
    },
    { immediate: true },
);

// Status writes change the entries: refresh the list whenever the status
// flips while the window is open. Not on opening: that read is on its way.
watch(
    () => [media.value, state.value?.status] as const,
    ([current, status], [previous, before]) => {
        if (current && current === previous && status !== before && isPlayable(current)) {
            void loadPlays();
        }
    },
);

const caption = computed(() => (media.value && state.value ? statusCaption(media.value, state.value, false) : null));
const facts = computed(() => (media.value && state.value ? statusFacts(media.value, state.value, caption.value !== null) : []));

const recordedAt = computed(() => (media.value && state.value ? recordedMoment(view.value, media.value, state.value) : null));
const stepName = computed(() => (media.value && state.value ? stepTitle(view.value, media.value, state.value) : null));

/** The one action of the view: what it says and does, its colour, and whether it takes a date. */
const primary = computed<{ label: string; icon: LucideIcon; tone: ActionTone; dated: boolean; act: () => void } | null>(() => {
    const current = media.value;
    const shown = state.value;
    const at = view.value;

    if (!current || !shown) {
        return null;
    }

    switch (at.name) {
        case 'complete':
            return {
                label: at.newAttempt ? addLabel(current) : playActionLabels(current).mark,
                icon: Check,
                tone: 'watched',
                dated: true,
                act: () => complete(at.newAttempt),
            };
        case 'drop':
            return {
                label: at.newAttempt ? addLabel(current) : trans('media.drop_this_title'),
                icon: Ban,
                tone: 'drop',
                dated: true,
                act: () => drop(at.newAttempt),
            };
        case 'correct':
            return { label: trans('common.save'), icon: Check, tone: 'progress', dated: false, act: saveCounter };
        case 'main':
            break;
        default:
            return null;
    }

    switch (primaryKind.value) {
        case 'mark':
            return { label: playActionLabels(current).mark, icon: Check, tone: 'watched', dated: true, act: () => complete(false) };
        case 'session':
            return {
                label: sessionLabel(current, shown),
                icon: position.value ? Check : Plus,
                tone: 'progress',
                dated: false,
                act: logSession,
            };
        case 'nextEpisode':
            return { label: nextEpisodeAction(shown), icon: Check, tone: 'watched', dated: true, act: watchNextEpisode };
        default:
            return null;
    }
});

const counterShown = computed(
    () =>
        withProgress.value &&
        ((view.value.name === 'main' && primaryKind.value === 'session') || ['complete', 'drop', 'correct'].includes(view.value.name)),
);

/** The session field adds a game's hours; every other count overwrites. */
const adding = computed(() => view.value.name === 'main' && !position.value);

/** What the field logs, where zero is a real position (back to the start) but no session to add; null for nothing. */
const counted = computed(() => (!adding.value && parseDecimal(amount.value) === 0 ? 0 : parseAmount(amount.value)));

/** The moment the action's side picked; null while the picked date is not a date. */
const pickedMoment = computed(() => watchedAtChoice(mode.value, customDate.value, recordedAt.value));

const showEpisodes = computed(() => !isStep.value && media.value !== null && !isPlayable(media.value) && (state.value?.watchedEpisodes ?? 0) > 0);

const releaseUnavailable = computed(() => media.value !== null && isPlayable(media.value) && !media.value.releaseDate);

const historySummary = computed(() => ({
    count: plays.value.length,
    last: plays.value.reduce<string | null>((latest, play) => (latest === null || play.watchedAt > latest ? play.watchedAt : latest), null),
}));

const rows = computed(() =>
    media.value && state.value
        ? rowItems(media.value, state.value, { history: plays.value.length > 0, cycles: cycles.value.length > 1 }, historySummary.value)
        : [],
);
const choices = computed(() => (media.value && state.value ? choiceItems(media.value, state.value) : []));
const attempts = computed(() => (media.value && state.value ? attemptItems(media.value, state.value) : []));

function pressRow(row: WindowRow): void {
    const current = media.value;
    const shown = state.value;

    if (!current || !shown) {
        return;
    }

    const note = rowText(row, current, shown, historySummary.value).description;

    switch (row) {
        case 'wholeRun':
            writeDated((when) => markWatched(current, when));
            break;
        case 'complete':
        case 'watchAgain':
            show({ name: 'complete', newAttempt: false, note });
            break;
        case 'drop':
            show({ name: 'drop', newAttempt: false, note });
            break;
        case 'hold':
            writeAndClose(() => setStatus(current, 'on_hold'));
            break;
        case 'change':
            show({ name: 'change' });
            break;
        case 'add':
            show({ name: 'add' });
            break;
        case 'startOver':
            writeAndClose(() => startOver(current));
            break;
        case 'skip':
            writeAndClose(() => setStatus(current, 'dropped'));
            break;
        case 'unskip':
            writeAndClose(() => setStatus(current, null));
            break;
        case 'toShow':
            close();
            break;
        case 'correctTotal':
            show({ name: 'correct' });
            break;
        case 'unmark':
            void unmark();
            break;
        case 'removeProgress':
            void resetProgress();
            break;
        case 'cycles':
            show({ name: 'cycles' });
            break;
        case 'history':
            unfolded.value = unfolded.value === 'history' ? null : 'history';
            break;
    }
}

async function pressChoice(choice: StatusChoice): Promise<void> {
    const current = media.value;
    const shown = state.value;

    if (!current || !shown) {
        return;
    }

    const item = choices.value.find((candidate) => candidate.id === choice);

    if (item?.current) {
        back();

        return;
    }

    const step = stepOf(choice);

    if (step !== null) {
        show({ name: step, newAttempt: false, note: item?.description ?? '' });

        return;
    }

    // Taking the completion out of the history is not undone by another click.
    const asks = removesCompletion(current, shown, choice);

    if (!asks || (await confirm({ message: completionRemovalWarning(current), confirmLabel: item?.label ?? '' }))) {
        writeAndClose(() => setStatus(current, choiceStatus(current, choice)));
    }
}

function pressAttempt(status: AttemptStatus): void {
    const current = media.value;

    if (!current) {
        return;
    }

    const step = stepOf(status);

    if (step !== null) {
        show({ name: step, newAttempt: true, note: attemptText(status, current).description });

        return;
    }

    writeAndClose(() => startOver(current, { status }));
}

// ---- Writes ----

function parseAmount(value: string | number): number | null {
    return media.value ? progressFromInput(media.value, value) : null;
}

/** A write that happens once, and is done. */
function writeAndClose(write: () => void): void {
    write();
    close();
}

function writeDated(write: (when: WatchedAtChoice) => void): void {
    const when = pickedMoment.value;

    if (when !== null) {
        writeAndClose(() => write(when));
    }
}

/**
 * Completing: the current attempt (a dropped one is finished, its drop
 * replaced, with the total the field shows), or a new one beside the history.
 */
function complete(newAttempt: boolean): void {
    const current = media.value;
    const count = withProgress.value ? parseAmount(amount.value) : null;

    if (current) {
        writeDated((when) =>
            newAttempt ? startOver(current, { status: 'completed', watchedAt: when, amount: count }) : markWatched(current, when, { amount: count }),
        );
    }
}

function drop(newAttempt: boolean): void {
    const current = media.value;
    const count = withProgress.value ? parseAmount(amount.value) : null;

    if (current) {
        writeDated((when) =>
            newAttempt ? startOver(current, { status: 'dropped', watchedAt: when, amount: count }) : setStatus(current, 'dropped', count, when),
        );
    }
}

/** Position counters overwrite ("I'm on page X"); games add the session's hours on top. */
function logSession(): void {
    const current = media.value;
    const logged = counted.value;

    if (current && logged !== null) {
        writeAndClose(() => logProgress(current, position.value ? { set: logged } : { add: logged }));
    }
}

/** The counter correction alone: overwrite the total and close. */
function saveCounter(): void {
    const current = media.value;
    const stored = counted.value;

    if (current && stored !== null && stored !== (state.value?.progress ?? 0)) {
        logProgress(current, { set: stored });
    }

    close();
}

/** The episode the show or season stands at — the others stay untouched. */
function watchNextEpisode(): void {
    const current = media.value;

    if (current) {
        writeDated((when) => markNextEpisodeWatched(current, when));
    }
}

/**
 * Undo an open attempt: the logged sessions and the "Playing" / "Reading"
 * status go away together, because they are one row server-side. Taking a
 * hold off is the other thing entirely and keeps them.
 */
async function resetProgress(): Promise<void> {
    const current = media.value;

    if (current && (await confirm({ message: trans('media.remove_progress_confirm'), confirmLabel: trans('media.remove_progress') }))) {
        writeAndClose(() => discardProgress(current));
    }
}

/** Deletes the plays of every watched episode of the cycle, so it asks first, naming how many. */
async function unmark(): Promise<void> {
    const current = media.value;
    const shown = state.value;

    if (!current || !shown) {
        return;
    }

    const confirmed = await confirm({
        message: countLabel(shown.cycle > 1 ? 'media.unmark_cycle_confirm' : 'media.unmark_confirm', unmarkCount(current, shown)),
        confirmLabel: trans('media.mark_as_unwatched'),
    });

    if (confirmed) {
        writeAndClose(() => unmarkWatched(current));
    }
}
</script>

<template>
    <AppModal :open="media !== null" :title="media?.title ?? ''" @update:open="(open: boolean) => !open && close()">
        <template v-if="media && state && isStep" #leading>
            <button
                type="button"
                :aria-label="trans('common.back')"
                class="bg-surface-raised text-ink-muted hover:text-ink mt-0.5 flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-lg transition-colors duration-150"
                @click="back"
            >
                <ArrowLeft class="size-4.5" />
            </button>
        </template>

        <template v-if="media && state" #meta>
            <span v-if="stepName" class="font-medium" :style="{ color: stepName.color }">{{ stepName.text }}</span>
            <template v-else>
                <MetaLine v-if="caption" :parts="caption.parts" class="min-w-0 font-medium" :style="{ color: caption.color }" />
                <Hairline v-if="caption && facts.length" class="mx-0" />
                <MetaLine v-if="facts.length" :parts="facts" class="text-ink-muted min-w-0" />
            </template>
        </template>

        <!-- Keyed by the title, so the parts holding a view of their own (the
             percent lens, an open history) start fresh with each one. -->
        <div v-if="media && state" :key="stateKey(media)" class="flex flex-col">
            <WatchedCycles v-if="view.name === 'cycles'" :media="media" :cycles="cycles" @undone="close" />

            <StatusRows v-else-if="view.name === 'change'" :rows="choices" @press="pressChoice" />

            <StatusRows v-else-if="view.name === 'add'" :rows="attempts" @press="pressAttempt" />

            <template v-else>
                <div v-if="primary || counterShown || showEpisodes" class="flex flex-col gap-3 px-5 pb-4">
                    <!-- What the step does to this title, said before the button. -->
                    <p v-if="(view.name === 'complete' || view.name === 'drop') && view.note" class="text-ink-muted m-0 text-sm">{{ view.note }}</p>

                    <EpisodeProgress v-if="showEpisodes" :watched="state.watchedEpisodes ?? 0" :aired="state.airedEpisodes ?? 0" />

                    <WatchedCounter v-if="counterShown" v-model="amount" :media="media" :adding="adding" />

                    <StatusAction
                        v-if="primary"
                        v-model:mode="mode"
                        v-model:date="customDate"
                        :label="primary.label"
                        :icon="primary.icon"
                        :tone="primary.tone"
                        :dated="primary.dated"
                        :release-date="media.releaseDate"
                        :release-precision="media.extra.releasePrecision"
                        :release-unavailable="releaseUnavailable"
                        :recorded-at="recordedAt"
                        :disabled="(primary.dated ? pickedMoment : counted) === null"
                        @act="primary.act()"
                    />
                </div>

                <template v-if="view.name === 'main' && rows.length">
                    <div v-if="primary || showEpisodes" class="border-line border-t" />
                    <StatusRows :rows="rows" :unfolded="unfolded" :blocked="pickedMoment ? null : 'wholeRun'" @press="pressRow">
                        <template #unfolded>
                            <div class="px-5 pb-2">
                                <WatchedHistory :media="media" :plays="plays" :with-progress="withProgress" @changed="loadPlays" @emptied="close" />
                            </div>
                        </template>
                    </StatusRows>
                </template>
            </template>
        </div>
    </AppModal>
</template>
