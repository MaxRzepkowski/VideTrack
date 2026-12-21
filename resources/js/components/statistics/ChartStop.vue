<script setup lang="ts">
import { useChartCursor } from '@/composables/useChartCursor';
import type { ArrowSteps } from '@/lib/arrowKeys';
import { HINT_STOP_CLASS } from '@/lib/ui';
import { useTemplateRef } from 'vue';

/**
 * A chart's one keyboard stop, named by what the chart shows: the arrows walk
 * the marks inside it (`useChartCursor`) and the bubble says each.
 */
const props = defineProps<{
    label: string;
    /** How the arrows move over a grid; a row of marks by default. */
    steps?: ArrowSteps;
}>();

const stop = useTemplateRef<HTMLElement>('stop');
const cursor = useChartCursor(stop, props.steps);
</script>

<template>
    <div
        ref="stop"
        tabindex="0"
        role="group"
        :aria-label="label"
        class="rounded-sm"
        :class="HINT_STOP_CLASS"
        @focus="cursor.onFocus"
        @blur="cursor.onBlur"
        @keydown="cursor.onKeydown"
    >
        <slot />
    </div>
</template>
