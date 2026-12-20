<script setup lang="ts">
import { SELECT_CLASS } from '@/lib/ui';
import { useTemplateRef, watch } from 'vue';

/**
 * A date among a panel's filters. Typed in by hand, a date is half there for
 * a while ("15.01.2" is the year 2 of its own), so it counts only once it is
 * whole: picked from the calendar or typed to the end (a year from 1000 on,
 * as `min` says) it is taken and folds the panel, as a pick from a list does;
 * Enter takes it the same way; leaving the field takes it and leaves the panel
 * open for the next field.
 */
const props = defineProps<{ label: string; value: string | null }>();

const emit = defineEmits<{ commit: [value: string | null] }>();

const field = useTemplateRef<HTMLLabelElement>('field');

/** The first year a whole date may carry; a year typed so far is still below it. */
const FIRST_YEAR = 1000;

// What was last asked for: leaving the field right after Enter (the panel
// folds and the cursor goes to its button) must not ask a second time.
let asked = props.value;
watch(
    () => props.value,
    (value) => (asked = value),
);

function commit(input: HTMLInputElement, fold: boolean): void {
    const next = input.value || null;

    if (next !== asked) {
        asked = next;
        emit('commit', next);
    }

    // The panel folds when a field has had its say, which a `change` from it tells.
    if (fold) {
        field.value?.dispatchEvent(new Event('change', { bubbles: true }));
    }
}

function changed(event: Event): void {
    const input = event.target as HTMLInputElement;

    if (Number(input.value.slice(0, 4)) >= FIRST_YEAR) {
        commit(input, true);
    }
}
</script>

<template>
    <label ref="field" class="flex flex-col gap-1.5">
        <span class="text-ink-muted text-base font-bold">{{ label }}</span>
        <input
            :value="value ?? ''"
            data-toolbar-control
            type="date"
            :min="`${FIRST_YEAR}-01-01`"
            :class="SELECT_CLASS"
            @change.stop="changed"
            @keydown.enter.prevent="commit($event.target as HTMLInputElement, true)"
            @blur="commit($event.target as HTMLInputElement, false)"
        />
    </label>
</template>
