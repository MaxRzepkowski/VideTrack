<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { useCopyToClipboard } from '@/composables/useCopyToClipboard';
import { SETTINGS_FIELD_CLASS } from '@/lib/ui';
import { Copy } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';

/**
 * A value to take elsewhere (an address, a token): whole at one click on
 * Copy, or selected as the cursor enters it, where the clipboard is denied.
 */
const props = defineProps<{
    id: string;
    value: string;
    /** What a refused clipboard says; the general words without it. */
    failure?: string;
}>();

const { copied, copy } = useCopyToClipboard(props.failure);
</script>

<template>
    <div class="flex gap-2">
        <input
            :id="props.id"
            readonly
            :value="props.value"
            :class="[SETTINGS_FIELD_CLASS, 'text-ink-secondary min-w-0 flex-1']"
            @focus="($event.target as HTMLInputElement).select()"
        />
        <Button type="button" variant="outline" class="h-auto shrink-0" @click="copy(props.value)">
            <Copy class="size-4" aria-hidden="true" />
            {{ copied ? trans('common.copied') : trans('common.copy') }}
        </Button>
    </div>
</template>
