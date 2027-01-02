<script setup lang="ts">
import { Checkbox } from '@/components/ui/checkbox';
import { earlierEpisodesLabel } from '@/lib/watchedModal';
import type { EarlierRun } from '@/types/generated';

/** The offer under the window's action: the episodes before this one, marked along with it. */
defineProps<{ run: EarlierRun }>();

const model = defineModel<boolean>({ required: true });
</script>

<template>
    <label class="flex cursor-pointer items-start gap-2.5">
        <Checkbox v-model:checked="model" class="mt-0.5" />
        <span class="text-ink-secondary text-base">{{ earlierEpisodesLabel(run) }}</span>
    </label>
</template>
