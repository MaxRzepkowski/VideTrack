<script setup lang="ts">
import { cn } from '@/lib/utils';
import { Primitive, type PrimitiveProps } from 'radix-vue';
import type { HTMLAttributes } from 'vue';
import { buttonVariants, type ButtonVariants } from '.';

interface Props extends PrimitiveProps {
    variant?: ButtonVariants['variant'];
    size?: ButtonVariants['size'];
    class?: HTMLAttributes['class'];
    /** Its work is under way: off to the reader and the pointer, the cursor stays on it (`v-busy`). */
    busy?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
    as: 'button',
    busy: false,
});
</script>

<template>
    <Primitive v-busy="busy" :as="as" :as-child="asChild" :class="cn(buttonVariants({ variant, size }), props.class)">
        <slot />
    </Primitive>
</template>
