<script setup lang="ts">
import { relativeTime } from '@/lib/dates';
import { formatDateTime } from '@/lib/format';
import { HINT_STOP_CLASS } from '@/lib/ui';

/**
 * A moment said relative to now ("2 hours ago", or a sentence holding it), its
 * exact date and hour in the hint. The keyboard stops on it too, so the exact
 * time is not the pointer's alone.
 */
defineProps<{ at: string }>();
</script>

<template>
    <time v-tooltip="formatDateTime(at)" :datetime="at" tabindex="0" class="rounded-sm" :class="HINT_STOP_CLASS">
        <slot>{{ relativeTime(at) }}</slot>
    </time>
</template>
