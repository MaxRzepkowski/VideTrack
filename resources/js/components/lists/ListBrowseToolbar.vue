<script setup lang="ts">
import PageToolbar from '@/components/PageToolbar.vue';
import SearchInput from '@/components/SearchInput.vue';
import SortControl from '@/components/SortControl.vue';
import TypeFilter from '@/components/TypeFilter.vue';
import type { ListBrowseParams } from '@/lib/lists';
import { inRegistryOrder } from '@/lib/mediaTypes';
import { SELECT_CLASS } from '@/lib/ui';
import type { ListBrowse, ListSort, SortDirection } from '@/types/generated';
import { trans, transChoice } from 'laravel-vue-i18n';
import { computed } from 'vue';

// The band over a list's grid: the search, the filter panel and the sort.
// The server searches, filters and sorts, so every change is a change of the
// address, which the page visits; rearranging steps every control aside but
// the count, as it shows the whole list in its own order.
const props = defineProps<{
    filters: ListBrowse;
    /** The types and genres on the whole list, not only on this page. */
    typeOptions: string[];
    genreOptions: string[];
    /** How many positions the list holds. */
    itemCount: number;
    /** How many of them the controls leave in view. */
    shown: number;
}>();

const emit = defineEmits<{ browse: [changes: ListBrowseParams] }>();

const searchQuery = computed<string | null>({ get: () => props.filters.q, set: (q) => emit('browse', { q: q ?? undefined }) });

const typeFilter = computed<string | null>({ get: () => props.filters.type, set: (type) => emit('browse', { type: type ?? undefined }) });

const genreFilter = computed<string | null>({ get: () => props.filters.genre, set: (genre) => emit('browse', { genre: genre ?? undefined }) });

// A new axis starts in its natural direction (the server's default): A–Z and
// the list's order from the top, the rest newest or highest first.
const sort = computed<string>({ get: () => props.filters.sort, set: (value) => emit('browse', { sort: value, dir: undefined }) });

const sortDir = computed<SortDirection>({ get: () => props.filters.dir, set: (dir) => emit('browse', { dir }) });

const typeOptionsInOrder = computed(() => inRegistryOrder(new Set(props.typeOptions)).map((type) => ({ type })));

const SORT_LABELS: Record<ListSort, () => string> = {
    order: () => trans('lists.list_order'),
    added: () => trans('common.date_added'),
    rating: () => trans('common.my_rating'),
    community: () => trans('common.community_rating'),
    release: () => trans('common.release_date'),
    total_runtime: () => trans('common.total_runtime'),
    az: () => trans('lists.a_z'),
};

const sortOptions = computed(() => (Object.keys(SORT_LABELS) as ListSort[]).map((value) => ({ value, label: SORT_LABELS[value]() })));

const activeFilterCount = computed(() => {
    const f = props.filters;

    return [f.type, f.genre, f.from, f.to].filter((value) => value !== null).length + [f.hideRated, f.hideCompleted].filter(Boolean).length;
});

// The panel's own reset: the search box is a separate control and survives it.
function clearFilters(): void {
    emit('browse', { type: undefined, genre: undefined, from: undefined, to: undefined, hide_rated: undefined, hide_completed: undefined });
}

function dateChanged(key: 'from' | 'to', event: Event): void {
    emit('browse', { [key]: (event.target as HTMLInputElement).value || undefined });
}

function toggled(key: 'hide_rated' | 'hide_completed', event: Event): void {
    emit('browse', { [key]: (event.target as HTMLInputElement).checked ? 1 : undefined });
}
</script>

<template>
    <!-- Rearranging is not browsing: the controls that would hide a position
         while you drag it step aside, panel included (`filter-count` null =
         no button). -->
    <PageToolbar
        variant="band"
        :count="transChoice('common.count_item', shown)"
        :filter-count="filters.editing ? null : activeFilterCount"
        @clear-filters="clearFilters"
    >
        <template v-if="!filters.editing" #search>
            <SearchInput v-model="searchQuery" />
        </template>

        <template #filters>
            <TypeFilter v-model="typeFilter" :options="typeOptionsInOrder" :total="itemCount" :labelled="true" />

            <label v-if="genreOptions.length > 0" class="flex flex-col gap-1.5">
                <span class="text-ink-muted text-base font-bold">{{ trans('common.genre') }}</span>
                <select v-model="genreFilter" data-toolbar-control :class="SELECT_CLASS">
                    <option :value="null">{{ trans('common.all') }}</option>
                    <option v-for="genre in genreOptions" :key="genre" :value="genre">{{ genre }}</option>
                </select>
            </label>

            <!-- The date range runs on when the position was added,
                 the only date a list has of its own. -->
            <label class="flex flex-col gap-1.5">
                <span class="text-ink-muted text-base font-bold">{{ trans('common.date_from') }}</span>
                <input :value="filters.from ?? ''" data-toolbar-control type="date" :class="SELECT_CLASS" @change="dateChanged('from', $event)" />
            </label>
            <label class="flex flex-col gap-1.5">
                <span class="text-ink-muted text-base font-bold">{{ trans('common.date_to') }}</span>
                <input :value="filters.to ?? ''" data-toolbar-control type="date" :class="SELECT_CLASS" @change="dateChanged('to', $event)" />
            </label>

            <!-- Native boxes, not ui/checkbox: their `change` is what folds
                 the filter panel away, as a select or a date does. -->
            <div class="flex flex-wrap items-center gap-4 pb-1">
                <label class="text-ink-secondary flex cursor-pointer items-center gap-2 text-base font-semibold">
                    <input :checked="filters.hideCompleted" type="checkbox" class="accent-brand size-4" @change="toggled('hide_completed', $event)" />
                    {{ trans('common.hide_completed') }}
                </label>
                <label class="text-ink-secondary flex cursor-pointer items-center gap-2 text-base font-semibold">
                    <input :checked="filters.hideRated" type="checkbox" class="accent-brand size-4" @change="toggled('hide_rated', $event)" />
                    {{ trans('common.hide_rated') }}
                </label>
            </div>
        </template>

        <template #sort>
            <SortControl v-if="!filters.editing && itemCount > 1" v-model:sort="sort" v-model:dir="sortDir" :options="sortOptions" />
        </template>
    </PageToolbar>
</template>
