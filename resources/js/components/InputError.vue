<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';

/**
 * A field's validation message. Given the id of the field it speaks of, it
 * marks that field invalid and described by the message, so a screen reader
 * reads both together, and when the form's answer brings a message the cursor
 * goes to the form's first invalid field. Without a field it finds (a message
 * about the whole form) it is announced on its own.
 */
const props = defineProps<{
    message?: string;
    /** The id of the field the message is about. */
    field?: string;
}>();

const messageId = (field: string): string => `${field}-error`;

/** Whether the field was found and carries the message; else the message speaks up itself. */
const linked = ref(false);

function describe(field: string | undefined, message: string | undefined): HTMLElement | null {
    const input = field === undefined ? null : document.getElementById(field);
    linked.value = input !== null;

    if (input === null || field === undefined) {
        return null;
    }

    const others = (input.getAttribute('aria-describedby') ?? '').split(' ').filter((id) => id !== '' && id !== messageId(field));

    if (message) {
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', [...others, messageId(field)].join(' '));
    } else {
        input.removeAttribute('aria-invalid');

        if (others.length > 0) {
            input.setAttribute('aria-describedby', others.join(' '));
        } else {
            input.removeAttribute('aria-describedby');
        }
    }

    return input;
}

watch(
    () => [props.field, props.message] as const,
    ([field, message], before) => {
        void nextTick(() => {
            const input = describe(field, message);

            // A message the form's answer just brought (not one the field was
            // shown with): the form's first invalid field takes the cursor,
            // where the reader can fix it. Every message of the same answer
            // asks for the same field.
            if (input !== null && message && before !== undefined && !before[1]) {
                (input.closest('form') ?? input.parentElement)?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
            }
        });
    },
    { immediate: true },
);

onBeforeUnmount(() => describe(props.field, undefined));
</script>

<template>
    <div v-show="message">
        <p :id="field === undefined ? undefined : messageId(field)" class="text-danger text-sm" :role="linked ? undefined : 'alert'">
            {{ message }}
        </p>
    </div>
</template>
