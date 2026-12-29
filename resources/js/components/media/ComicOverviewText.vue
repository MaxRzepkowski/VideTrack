<script setup lang="ts">
import type { ComicTextPart } from '@/types/generated';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{ parts: ComicTextPart[] }>();

function destination(part: ComicTextPart): string | null {
    if (part.characterRef) return route('characters.details', { ref: part.characterRef });
    if (part.comicRef) return route('title.details', { type: 'comic', ref: part.comicRef });
    if (part.issueId) return route('issue.link', { issue: part.issueId });
    return null;
}

const runs = computed(() => props.parts.map((part) => ({ ...part, href: destination(part) })));
</script>

<template>
    <template v-for="(part, index) in runs" :key="index">
        <span
            :role="part.heading ? 'heading' : undefined"
            :aria-level="part.heading ?? undefined"
            :class="[part.heading && 'text-ink font-bold', part.heading === 3 && 'text-lg']"
            ><Link v-if="part.href" :href="part.href" class="text-brand-soft underline-offset-2 hover:underline">{{ part.text }}</Link
            ><template v-else>{{ part.text }}</template></span
        >
    </template>
</template>
