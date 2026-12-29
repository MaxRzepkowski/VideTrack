<script setup lang="ts">
import { formatNumber } from '@/lib/format';
import { ICON_BUTTON_CLASS } from '@/lib/ui';
import { trans } from 'laravel-vue-i18n';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed, nextTick, useTemplateRef, watch } from 'vue';

const props = defineProps<{
    currentPage: number;
    totalPages: number;
    compact?: boolean;
}>();

const emit = defineEmits<{ goto: [page: number] }>();

/**
 * Compact page list: first and last always visible, a window around the
 * current page, `null` marks an ellipsis.
 */
const pages = computed<(number | null)[]>(() => {
    const total = props.totalPages;
    const current = props.currentPage;

    if (total <= 7) {
        return Array.from({ length: total }, (_, i) => i + 1);
    }

    const window = [current - 1, current, current + 1].filter((page) => page > 1 && page < total);
    const result: (number | null)[] = [1];

    if ((window[0] ?? total) > 2) {
        result.push(null);
    }

    result.push(...window);

    if ((window[window.length - 1] ?? 1) < total - 1) {
        result.push(null);
    }

    result.push(total);

    return result;
});

const nav = useTemplateRef<HTMLElement>('nav');
let asked: number | null = null;

function goto(page: number): void {
    if (page >= 1 && page <= props.totalPages && page !== props.currentPage) {
        asked = page;
        emit('goto', page);
    }
}

function jump(event: Event): void {
    const field = event.target as HTMLInputElement;
    const page = Number(field.value);
    field.value = String(props.currentPage);
    if (Number.isInteger(page)) goto(page);
}

// A new page starts where its results do: the cursor goes to the start of the
// results it belongs to (`data-results`), not left on a number at the bottom
// of a list it has to walk back up.
watch(
    () => props.currentPage,
    (page) => {
        const arrived = page === asked;
        asked = null;

        if (arrived) {
            // The page scrolls on its own terms; the cursor only moves.
            void nextTick(() => nav.value?.closest<HTMLElement>('[data-results]')?.focus({ preventScroll: true }));
        }
    },
);
</script>

<template>
    <nav v-if="totalPages > 1" ref="nav" class="flex flex-wrap items-center justify-center gap-2" :aria-label="trans('app.pagination')">
        <button
            v-tooltip="trans('common.previous_page')"
            :aria-label="trans('common.previous_page')"
            type="button"
            :class="ICON_BUTTON_CLASS"
            :disabled="currentPage <= 1"
            @click="goto(currentPage - 1)"
        >
            <ChevronLeft class="size-4" />
        </button>

        <div v-if="compact" class="text-ink-muted flex items-center gap-2 text-base tabular-nums">
            <input
                type="text"
                inputmode="numeric"
                autocomplete="off"
                :aria-label="trans('common.page_current_of_total', { current: formatNumber(currentPage), total: formatNumber(totalPages) })"
                :value="currentPage"
                :maxlength="String(totalPages).length"
                class="text-ink hover:bg-surface-raised focus:bg-surface-raised h-10 min-w-10 rounded-lg text-center font-semibold"
                :style="{ width: String(totalPages).length + 2 + 'ch' }"
                @focus="($event.target as HTMLInputElement).select()"
                @keydown.enter.prevent="jump"
                @keydown.esc="($event.target as HTMLInputElement).blur()"
                @blur="($event.target as HTMLInputElement).value = String(currentPage)"
            />
            <span aria-hidden="true" class="pr-2">/ {{ formatNumber(totalPages) }}</span>
        </div>
        <template v-else>
            <template v-for="(page, index) in pages" :key="`${index}-${page ?? 'gap'}`">
                <span v-if="page === null" class="text-ink-faint px-1 text-sm">…</span>
                <button
                    v-else
                    type="button"
                    class="flex h-10 min-w-10 items-center justify-center rounded-lg border px-2 text-sm font-semibold transition-colors duration-150"
                    :class="
                        page === currentPage
                            ? 'border-brand bg-brand text-on-accent'
                            : 'border-line bg-surface text-ink-secondary hover:border-line-strong'
                    "
                    :aria-current="page === currentPage ? 'page' : undefined"
                    @click="goto(page)"
                >
                    {{ formatNumber(page) }}
                </button>
            </template>
        </template>

        <button
            v-tooltip="trans('common.next_page')"
            :aria-label="trans('common.next_page')"
            type="button"
            :class="ICON_BUTTON_CLASS"
            :disabled="currentPage >= totalPages"
            @click="goto(currentPage + 1)"
        >
            <ChevronRight class="size-4" />
        </button>
    </nav>
</template>
