<script setup lang="ts">
// The heading over a calendar day's column: its name and its date, ruled off.
// Today takes the brand tint; a day of the month next door reads faint. Both
// places that show days put them under a section's `h2`, so a day is an `h3`.
defineProps<{
    label: string;
    date: string;
    today?: boolean;
    filler?: boolean;
}>();
</script>

<template>
    <h3 class="border-b-2 pb-2" :class="filler ? 'border-line-subtle/50' : 'border-line-subtle'">
        <span class="block text-base font-bold first-letter:uppercase" :class="filler ? 'text-ink-faint' : today ? 'text-brand-soft' : 'text-ink'">
            {{ label }}
        </span>
        <span class="block text-sm" :class="filler ? 'text-ink-faint' : 'text-ink-muted'">{{ date }}</span>
    </h3>
</template>
