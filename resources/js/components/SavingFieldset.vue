<script setup lang="ts">
import { useFocusThroughSave } from '@/composables/useFocusThroughSave';

/**
 * A form's fields, off while it saves so nothing changes under the request,
 * with the cursor given back to the field it stood in once the save is over:
 * a disabled field drops it to the top of the page.
 */
const props = defineProps<{ processing: boolean }>();

useFocusThroughSave(() => props.processing);
</script>

<template>
    <fieldset :disabled="processing">
        <slot />
    </fieldset>
</template>
