<script setup lang="ts">
import TextLink from '@/components/TextLink.vue';
import type { NonEmpty } from '@/types';
import { trans } from 'laravel-vue-i18n';

/**
 * The way back above a page's title: the pages it was reached through,
 * farthest first. The page itself is not among them, its heading says it.
 */
defineProps<{ levels: NonEmpty<{ label: string; href: string }> }>();
</script>

<template>
    <nav class="mb-3 flex flex-wrap items-center gap-x-3 gap-y-1 text-base" :aria-label="trans('common.way_back')">
        <template v-for="(level, index) in levels" :key="level.href">
            <span v-if="index > 0" class="bg-line h-3 w-px shrink-0" aria-hidden="true"></span>
            <TextLink :href="level.href">{{ level.label }}</TextLink>
        </template>
    </nav>
</template>
