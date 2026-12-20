<script setup lang="ts">
import { Separator } from '@/components/ui/separator';

interface Props {
    title: string;
    description?: string;
}

defineProps<Props>();
</script>

<template>
    <div class="mb-8 space-y-0.5">
        <!-- The page's own title: the settings pages have no other. -->
        <h1 class="text-xl font-semibold tracking-tight">{{ title }}</h1>
        <p v-if="description" class="text-ink-muted text-base">
            {{ description }}
        </p>
    </div>
    <Separator class="my-6" />
</template>
