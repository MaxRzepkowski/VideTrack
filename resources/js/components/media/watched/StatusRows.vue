<script setup lang="ts" generic="Id extends string">
import MenuRow from '@/components/MenuRow.vue';
import type { StatusRowItem } from '@/lib/statusWindowItems';
import { rowTint } from '@/lib/ui';
import { TONE_LOOK } from '@/lib/watchedModal';
import { Check, ChevronDown, ChevronRight } from '@lucide/vue';

/**
 * The rows of the status window: each a write of its own, a step to one, a
 * link, or a part that unfolds in place (the `unfolded` slot, under its row).
 */
defineProps<{
    rows: StatusRowItem<Id>[];
    /** The row whose part is unfolded. */
    unfolded?: Id | null;
    /** The row that cannot write yet, as it takes the date still missing. */
    blocked?: Id | null;
}>();

defineEmits<{ press: [id: Id] }>();

function tint(row: StatusRowItem<string>): Record<string, string> {
    return rowTint(row.look.tone === 'neutral' ? 'neutral' : TONE_LOOK[row.look.tone].tint);
}
</script>

<template>
    <div class="py-2">
        <template v-for="row in rows" :key="row.id">
            <MenuRow
                inset="dialog"
                :data-status-row="row.id"
                :href="row.href"
                :disabled="blocked === row.id || undefined"
                :icon="row.look.icon"
                :label="row.label"
                :description="row.description || undefined"
                :style="tint(row)"
                :aria-current="row.current ? 'true' : undefined"
                :aria-expanded="row.leads === 'unfold' ? unfolded === row.id : undefined"
                @click="$emit('press', row.id)"
            >
                <template #trailing>
                    <Check v-if="row.current" class="text-ink-muted size-4.5 shrink-0" aria-hidden="true" />
                    <ChevronRight v-else-if="row.leads === 'step'" class="text-ink-muted size-4.5 shrink-0" aria-hidden="true" />
                    <ChevronDown
                        v-else-if="row.leads === 'unfold'"
                        class="text-ink-muted size-4.5 shrink-0 transition-transform duration-200"
                        :class="unfolded === row.id ? 'rotate-180' : ''"
                        aria-hidden="true"
                    />
                </template>
            </MenuRow>
            <slot v-if="row.leads === 'unfold' && unfolded === row.id" name="unfolded" />
        </template>
    </div>
</template>
