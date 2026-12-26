<script setup lang="ts">
import UserAvatar from '@/components/users/UserAvatar.vue';
import { Link } from '@inertiajs/vue3';

/** Whose page or list this is: the picture and the name, leading to their profile where there is one. */
withDefaults(defineProps<{ name: string; avatar?: string | null; href?: string | null }>(), { avatar: null, href: null });
</script>

<template>
    <component
        :is="href === null ? 'div' : Link"
        :href="href ?? undefined"
        class="group border-line bg-surface flex h-9 items-center gap-2 rounded-full border py-1 pr-3.5 pl-1"
    >
        <UserAvatar :name="name" :avatar="avatar" size="pill" />
        <span class="text-ink text-base font-semibold transition-colors duration-150" :class="href !== null && 'group-hover:text-brand-soft'">
            {{ name }}
        </span>
    </component>
</template>
