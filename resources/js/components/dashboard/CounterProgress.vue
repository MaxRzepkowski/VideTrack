<script setup lang="ts">
import ProgressCaption from '@/components/media/ProgressCaption.vue';
import type { ProgressView } from '@/lib/progress';

// The strip under a title with its own counter: a bar where the counter has a
// total to fill, and the caption that reads it.
defineProps<{ view: ProgressView }>();
</script>

<template>
    <div v-if="view.percent !== null" class="bg-line h-1.5 w-full overflow-hidden rounded-full">
        <div class="bg-brand h-full rounded-full transition-[width] duration-300" :style="{ width: `${view.percent}%` }"></div>
    </div>
    <ProgressCaption :text="view.caption" :mobile-text="view.mobileCaption" :remaining="view.remaining" />
</template>
