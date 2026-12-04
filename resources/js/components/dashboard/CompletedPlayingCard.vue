<script setup lang="ts">
import CompletedCard from '@/components/dashboard/CompletedCard.vue';
import CounterProgress from '@/components/dashboard/CounterProgress.vue';
import type { FinishedPlaying } from '@/composables/useFinishedPlaying';
import { counterView } from '@/lib/progress';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';

// The Currently Playing / Reading card of a title finished on this page: the
// same caption and strip as the entry it replaces, at its finish.
const props = defineProps<{ entry: FinishedPlaying }>();

const progress = computed(() => counterView(props.entry.media, props.entry.amount));
</script>

<template>
    <CompletedCard :media="entry.media" :subtitle="String(entry.media.year ?? trans('common.n_a'))">
        <CounterProgress :view="progress" />
    </CompletedCard>
</template>
