<script setup lang="ts">
/**
 * A message that comes and goes in one place (a failure, "sent"). It stays in
 * the page, empty and out of sight when there is nothing to say, so a screen
 * reader hears every new text it gets; one put in the page with its text is
 * often not heard at all.
 */
withDefaults(
    defineProps<{
        message?: string | null;
        /** Read out at once, over whatever is being read: a failure. */
        urgent?: boolean;
    }>(),
    { message: null, urgent: false },
);
</script>

<template>
    <p :role="urgent ? 'alert' : 'status'" :class="message ? undefined : 'sr-only'">
        {{ message ?? '' }}
        <!-- What goes with the message (a link on to it), only while it is said. -->
        <slot v-if="message" />
    </p>
</template>
