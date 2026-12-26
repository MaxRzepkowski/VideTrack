<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { useCopyToClipboard } from '@/composables/useCopyToClipboard';
import { SETTINGS_FIELD_CLASS } from '@/lib/ui';
import { cn } from '@/lib/utils';
import { Copy } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';

/**
 * A value to take elsewhere (an address, a token, a template): whole at one
 * click on Copy, or selected as the cursor enters it, where the clipboard is
 * denied. One of several lines keeps them, its button below.
 */
const props = withDefaults(
    defineProps<{
        id: string;
        value: string;
        /** Names the field for a screen reader where no label stands above it. */
        label?: string;
        /** What a refused clipboard says; the general words without it. */
        failure?: string;
        /** Takes the cursor as it appears: a value shown only this once. */
        takesCursor?: boolean;
    }>(),
    { label: undefined, failure: undefined, takesCursor: false },
);

const { copied, copy } = useCopyToClipboard(props.failure);

const lines = computed(() => props.value.split('\n').length);

function selectAll(event: FocusEvent): void {
    (event.target as HTMLInputElement | HTMLTextAreaElement).select();
}
</script>

<template>
    <div :class="['flex gap-2', { 'flex-col items-start': lines > 1 }]">
        <textarea
            v-if="lines > 1"
            :id="props.id"
            v-autofocus="props.takesCursor"
            readonly
            wrap="off"
            :rows="lines"
            :value="props.value"
            :aria-label="props.label"
            :class="cn(SETTINGS_FIELD_CLASS, 'text-ink-secondary block w-full resize-none font-mono text-sm')"
            @focus="selectAll"
        />
        <input
            v-else
            :id="props.id"
            v-autofocus="props.takesCursor"
            readonly
            :value="props.value"
            :aria-label="props.label"
            :class="[SETTINGS_FIELD_CLASS, 'text-ink-secondary min-w-0 flex-1']"
            @focus="selectAll"
        />
        <Button type="button" variant="outline" :class="lines > 1 ? 'h-10 py-2' : 'h-auto shrink-0'" @click="copy(props.value)">
            <Copy class="size-4" aria-hidden="true" />
            {{ copied ? trans('common.copied') : trans('common.copy') }}
        </Button>
    </div>
</template>
