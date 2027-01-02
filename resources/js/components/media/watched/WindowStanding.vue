<script setup lang="ts">
import Hairline from '@/components/Hairline.vue';
import MetaLine from '@/components/MetaLine.vue';
import type { WindowStep } from '@/lib/statusWindow';
import { stepTitle } from '@/lib/statusWindowItems';
import { statusCaption, statusFacts } from '@/lib/watchedModal';
import type { UserMediaState } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import { computed } from 'vue';

/** The line under the window's title: what the open step does, else where the title stands. */
const props = defineProps<{ media: MediaSummary; state: UserMediaState; view: WindowStep }>();

const stepName = computed(() => stepTitle(props.view, props.media, props.state));
const caption = computed(() => statusCaption(props.media, props.state, false));
const facts = computed(() => statusFacts(props.media, props.state, caption.value !== null));
</script>

<template>
    <span v-if="stepName" class="font-medium" :style="{ color: stepName.color }">{{ stepName.text }}</span>
    <template v-else>
        <MetaLine v-if="caption" :parts="caption.parts" class="min-w-0 font-medium" :style="{ color: caption.color }" />
        <Hairline v-if="caption && facts.length" class="mx-0" />
        <MetaLine v-if="facts.length" :parts="facts" class="text-ink-muted min-w-0" />
    </template>
</template>
