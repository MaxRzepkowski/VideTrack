<script setup lang="ts">
import { confirm } from '@/composables/useConfirm';
import { useMediaActions } from '@/composables/useMediaActions';
import { cursorAfterRemoval } from '@/lib/removalFocus';
import { historyRemoval } from '@/lib/statusWindowText';
import { formatDateTime } from '@/lib/format';
import { formatProgress, positionText, progressFromInput, progressInputMax, progressInputStep, progressToInput } from '@/lib/progress';
import type { MediaSummary, PlayEntry } from '@/types/media';
import { trans } from 'laravel-vue-i18n';
import { Check, Pencil, Trash2 } from '@lucide/vue';
import { computed, ref, useTemplateRef, watch } from 'vue';

// The attempt list: every completion and drop with its date, each one
// correctable (the hours or pages it cost) and removable on its own.
const props = defineProps<{
    media: MediaSummary;
    plays: PlayEntry[];
    /** The title counts progress, so every entry carries an amount. */
    withProgress: boolean;
}>();

const emit = defineEmits<{
    /** An entry changed or went: the list is stale. */
    changed: [];
    /** The last entry went: there is no history left to show. */
    emptied: [];
}>();

const { updatePlay, deletePlay } = useMediaActions();

const position = computed(() => positionText(props.media));

const editingId = ref<number | null>(null);
const editAmount = ref<string | number>('');
let initialInput = '';

const history = useTemplateRef<HTMLElement>('history');

watch(
    editingId,
    (id, previous) => {
        const row = history.value?.querySelector(`[data-play-row="${id ?? previous}"]`);
        row?.querySelector<HTMLElement>(id === null ? 'button' : 'input')?.focus();
    },
    { flush: 'post' },
);

function startEdit(play: PlayEntry): void {
    editingId.value = play.id;
    initialInput = progressToInput(props.media, play.amount);
    editAmount.value = initialInput;
}

async function saveEdit(play: PlayEntry): Promise<void> {
    editingId.value = null;

    // Hours are rounded for display and today's page limit can be lower than the recorded count.
    if (String(editAmount.value) === initialInput) {
        return;
    }

    const edited = progressFromInput(props.media, editAmount.value);

    if (edited !== play.amount && (await updatePlay(props.media, play.id, edited))) {
        emit('changed');
    }
}

const removal = computed(() => historyRemoval(props.media));

async function remove(play: PlayEntry, event: MouseEvent): Promise<void> {
    const trigger = event.currentTarget as HTMLButtonElement;
    const dialog = trigger.closest('[role="dialog"]');
    const move = cursorAfterRemoval(
        trigger,
        '[data-play-row]',
        (row) => row.querySelector('input, button'),
        () => null,
    );
    const confirmed = await confirm(removal.value);

    // Removing the last entry leaves nothing of the title's history to show —
    // the modal closes instead of collapsing the list under the cursor.
    const wasLast = props.plays.length === 1;

    if (!confirmed || !(await deletePlay(props.media, play.id))) {
        return;
    }

    // Radix restores the trigger on unmount and resumes the parent focus scope
    // on the next task. A fast delete can otherwise remove the trigger first.
    const closing = document.querySelector('[role="dialog"][data-state="closed"]');
    if (closing) {
        await Promise.allSettled(closing.getAnimations().map((animation) => animation.finished));
        await new Promise<void>((resume) => requestAnimationFrame(() => setTimeout(resume, 0)));
    }

    if (wasLast) {
        emit('emptied');

        return;
    }

    if (history.value && (document.activeElement === trigger || document.activeElement === dialog)) {
        move();
    }

    emit('changed');
}
</script>

<template>
    <div ref="history" class="mt-1 flex max-h-[34dvh] flex-col overflow-y-auto">
        <div v-for="play in plays" :key="play.id" :data-play-row="play.id" class="border-line-subtle group flex items-center gap-3 border-b py-2.5">
            <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-sm wrap-anywhere">
                <span class="text-ink-secondary tabular-nums">{{ formatDateTime(play.watchedAt) }}</span>
                <span v-if="play.outcome === 'dropped'" class="text-status-dropped font-semibold">{{ trans('common.dropped') }}</span>
                <!-- Which cycle the attempt belongs to. The first one is the norm
                 and goes unsaid. -->
                <span v-if="play.cycle > 1" class="text-ink-faint font-semibold">{{
                    trans('media.cycle_number', { number: String(play.cycle) })
                }}</span>
            </div>

            <template v-if="editingId === play.id">
                <input
                    v-model="editAmount"
                    type="number"
                    min="0"
                    :max="progressInputMax(media) ?? undefined"
                    :step="progressInputStep(media)"
                    :placeholder="position ? trans('media.e_g_250') : trans('media.e_g_40')"
                    :aria-label="position?.editAmounts ?? trans('media.edit_hours')"
                    class="border-line bg-surface text-ink focus:border-brand-soft ml-auto w-20 rounded-lg border px-2.5 py-1 text-base font-semibold tabular-nums [color-scheme:dark] focus:outline-none"
                    @keydown.enter.prevent="saveEdit(play)"
                />
                <button
                    v-tooltip="trans('common.save')"
                    type="button"
                    class="bg-brand text-on-accent flex size-7 shrink-0 items-center justify-center rounded-lg transition-opacity duration-150 hover:opacity-90"
                    @click="saveEdit(play)"
                >
                    <Check class="size-4" :stroke-width="2.5" />
                </button>
            </template>

            <template v-else>
                <span v-if="withProgress" class="text-ink ml-auto text-sm font-semibold whitespace-nowrap tabular-nums">
                    <template v-if="formatProgress(media, play.amount) !== null">{{ formatProgress(media, play.amount) }}</template>
                    <!-- Nothing recorded reads as a dash; a screen reader hears the sentence, not "minus". -->
                    <template v-else>
                        <span aria-hidden="true">–</span>
                        <span class="sr-only">{{ position?.noneRecorded ?? trans('media.no_playtime_recorded') }}</span>
                    </template>
                </span>
                <span v-else class="ml-auto"></span>
                <!-- Revealed on hover where there is one; a touch screen has
                     none, so there they simply stay. -->
                <span
                    class="flex shrink-0 gap-0.5 opacity-0 transition-opacity duration-150 group-hover:opacity-100 focus-within:opacity-100 pointer-coarse:opacity-100"
                >
                    <button
                        v-if="withProgress"
                        v-tooltip="position?.editAmounts ?? trans('media.edit_hours')"
                        type="button"
                        class="text-ink-faint hover:bg-surface-raised hover:text-ink flex size-7 items-center justify-center rounded-lg transition-colors duration-150"
                        @click="startEdit(play)"
                    >
                        <Pencil class="size-4" />
                    </button>
                    <button
                        v-tooltip="removal.confirmLabel"
                        type="button"
                        class="text-ink-faint hover:bg-surface-raised hover:text-danger flex size-7 items-center justify-center rounded-lg transition-colors duration-150"
                        @click="remove(play, $event)"
                    >
                        <Trash2 class="size-4" />
                    </button>
                </span>
            </template>
        </div>
    </div>
</template>
