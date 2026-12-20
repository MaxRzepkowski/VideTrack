<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { nextTick } from 'vue';
import { ChevronDown, ChevronsDown, ChevronsUp, ChevronUp } from '@lucide/vue';

// The touch- and keyboard-friendly side of a hand-arranged order: step a card
// up or down, or jump it to either end. Drag & drop does not fire on touch.
defineProps<{ first: boolean; last: boolean }>();

const emit = defineEmits<{ move: [delta: number]; edge: [edge: 'top' | 'bottom'] }>();

const BUTTON =
    'text-ink-secondary hover:text-ink flex size-8 items-center justify-center rounded-md bg-scrim/70 transition-colors duration-150 aria-disabled:cursor-default aria-disabled:opacity-30';

// A button at the end of the line stays where the cursor can rest on it
// (`aria-disabled`, not `disabled`, which would drop the focus to the page),
// and the card it moves takes the cursor along: moving the card's node in the
// list drops its focus, so the same button takes it back.
function moved(event: MouseEvent): void {
    const button = event.currentTarget as HTMLButtonElement;
    void nextTick(() => button.focus());
}
</script>

<template>
    <div class="absolute inset-x-0 bottom-0 flex justify-center gap-1.5 p-2">
        <button
            v-tooltip="trans('lists.move_to_top')"
            :aria-label="trans('lists.move_to_top')"
            type="button"
            :aria-disabled="first || undefined"
            :class="BUTTON"
            @click="first || (emit('edge', 'top'), moved($event))"
        >
            <ChevronsUp class="size-4" :stroke-width="2.4" />
        </button>
        <button
            v-tooltip="trans('lists.move_up')"
            :aria-label="trans('lists.move_up')"
            type="button"
            :aria-disabled="first || undefined"
            :class="BUTTON"
            @click="first || (emit('move', -1), moved($event))"
        >
            <ChevronUp class="size-4" :stroke-width="2.4" />
        </button>
        <button
            v-tooltip="trans('lists.move_down')"
            :aria-label="trans('lists.move_down')"
            type="button"
            :aria-disabled="last || undefined"
            :class="BUTTON"
            @click="last || (emit('move', 1), moved($event))"
        >
            <ChevronDown class="size-4" :stroke-width="2.4" />
        </button>
        <button
            v-tooltip="trans('lists.move_to_bottom')"
            :aria-label="trans('lists.move_to_bottom')"
            type="button"
            :aria-disabled="last || undefined"
            :class="BUTTON"
            @click="last || (emit('edge', 'bottom'), moved($event))"
        >
            <ChevronsDown class="size-4" :stroke-width="2.4" />
        </button>
    </div>
</template>
