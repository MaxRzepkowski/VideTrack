<script setup lang="ts">
import { countLabel } from '@/lib/counts';

// A short position leaves room for the remaining count on the same line.
// Longer captions such as an average rating need the full card width.
withDefaults(defineProps<{ text: string; mobileText?: string | null; remaining?: number | null; stacked?: boolean }>(), { mobileText: null });
</script>

<template>
    <div class="text-caption mt-2 flex" :class="stacked ? 'flex-col gap-0.5 text-pretty wrap-anywhere' : 'items-center gap-2'">
        <span class="text-ink-secondary" :class="{ 'max-w-full shrink-0 truncate': !stacked }">
            <span v-if="mobileText" class="xs:hidden">{{ mobileText }}</span>
            <span :class="mobileText ? 'xs:inline hidden' : undefined">{{ text }}</span>
        </span>
        <template v-if="remaining !== null && remaining !== undefined">
            <span v-if="!stacked" class="bg-line h-2 w-px shrink-0" aria-hidden="true"></span>
            <span class="text-ink-muted" :class="{ 'min-w-0 truncate': !stacked }">{{ countLabel('media.count_remaining', remaining) }}</span>
        </template>
    </div>
</template>
