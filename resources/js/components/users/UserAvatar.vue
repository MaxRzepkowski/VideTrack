<script setup lang="ts">
import { getInitials } from '@/lib/format';
import { computed } from 'vue';

/**
 * An account's picture, or its initials where it has none. Decoration: what
 * stands beside it, or the control it fills, already says whose it is.
 */
const props = defineProps<{ name: string; avatar: string | null; size: 'pill' | 'menu' | 'card' }>();

const SIZES = {
    pill: { box: 'text-initials size-7 rounded-full font-bold', pixels: 28 },
    menu: { box: 'size-10 rounded-[10px] text-base font-bold', pixels: 40 },
    card: { box: 'size-14 rounded-full text-lg font-extrabold', pixels: 56 },
};

const look = computed(() => SIZES[props.size]);
</script>

<template>
    <span
        class="from-brand to-brand-strong text-on-accent flex shrink-0 items-center justify-center overflow-hidden bg-gradient-to-br"
        :class="look.box"
    >
        <img v-if="avatar" :src="avatar" alt="" :width="look.pixels" :height="look.pixels" loading="lazy" class="h-full w-full object-cover" />
        <span v-else aria-hidden="true">{{ getInitials(name) }}</span>
    </span>
</template>
