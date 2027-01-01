<script setup lang="ts">
import { viewingDate } from '@/lib/viewingDate';
import { confirm } from '@/composables/useConfirm';
import { useMediaActions } from '@/composables/useMediaActions';
import { cursorAfterRemoval } from '@/lib/removalFocus';
import { entryEditLabel, historyRemoval } from '@/lib/statusWindowText';
import { formatProgress, positionText } from '@/lib/progress';
import type { MediaSummary, PlayEntry } from '@/types/media';
import { trans } from 'laravel-vue-i18n';
import { Pencil, Trash2 } from '@lucide/vue';
import { computed, useTemplateRef } from 'vue';

// The attempt list: every completion and drop with its date, each one
// removable on its own and correctable in a step of the window.
const props = defineProps<{
    media: MediaSummary;
    plays: PlayEntry[];
    /** The title counts progress, so every entry carries an amount. */
    withProgress: boolean;
}>();

const emit = defineEmits<{
    /** An entry is to be corrected: its date, and what it cost. */
    edit: [play: PlayEntry];
    /** An entry went: the list is stale. */
    changed: [];
    /** The last entry went: there is no history left to show. */
    emptied: [];
}>();

const { deletePlay } = useMediaActions();

const position = computed(() => positionText(props.media));

const history = useTemplateRef<HTMLElement>('history');

const removal = computed(() => historyRemoval(props.media));

async function remove(play: PlayEntry, event: MouseEvent): Promise<void> {
    const trigger = event.currentTarget as HTMLButtonElement;
    const dialog = trigger.closest('[role="dialog"]');
    const move = cursorAfterRemoval(
        trigger,
        '[data-play-row]',
        (row) => row.querySelector('button'),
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
                <span class="text-ink-secondary tabular-nums">{{ viewingDate(play.watchedAt) }}</span>
                <span v-if="play.outcome === 'dropped'" class="text-status-dropped font-semibold">{{ trans('common.dropped') }}</span>
                <!-- Which cycle the attempt belongs to. The first one is the norm
                 and goes unsaid. -->
                <span v-if="play.cycle > 1" class="text-ink-faint font-semibold">{{
                    trans('media.cycle_number', { number: String(play.cycle) })
                }}</span>
            </div>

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
                    v-tooltip="entryEditLabel(media)"
                    :data-status-row="`play-${play.id}`"
                    type="button"
                    class="text-ink-faint hover:bg-surface-raised hover:text-ink flex size-7 items-center justify-center rounded-lg transition-colors duration-150"
                    @click="emit('edit', play)"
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
        </div>
    </div>
</template>
