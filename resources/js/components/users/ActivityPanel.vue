<script setup lang="ts">
import { HINT_STOP_CLASS } from '@/lib/ui';
import FilterDateField from '@/components/FilterDateField.vue';
import EmptyState from '@/components/EmptyState.vue';
import MediaCard from '@/components/media/MediaCard.vue';
import MediaGrid from '@/components/media/MediaGrid.vue';
import PageToolbar from '@/components/PageToolbar.vue';
import ActivityCaption from '@/components/users/ActivityCaption.vue';
import Pagination from '@/components/Pagination.vue';
import SearchInput from '@/components/SearchInput.vue';
import SortControl from '@/components/SortControl.vue';
import TypeFilter from '@/components/TypeFilter.vue';
import { leafCode, showTitleOf } from '@/lib/badges';
import { countLabel } from '@/lib/counts';
import { emptyResults } from '@/lib/emptyResults';
import { formatDayKey, formatNumber, formatRuntime } from '@/lib/format';
import { unitGlyph } from '@/lib/progress';
import { SELECT_CLASS } from '@/lib/ui';
import type { ActivitySort } from '@/types/generated';
import type { ActivityEntry, ActivityFilters } from '@/types/media';
import type { PageInfo } from '@/types/pagination';
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { CalendarDays, Clock, LayoutGrid, type LucideIcon } from '@lucide/vue';
import { computed } from 'vue';

// What a day of a log panel cost, by unit. Time and reading counters never add
// up, and playtime stays apart from watch time — one finished 400-hour game
// would otherwise swallow the day. Icons match the dashboard stat tiles.
const DAY_UNITS = ['watch', 'minutes', 'pages', 'chapters', 'issues'] as const;

type DayUnit = (typeof DAY_UNITS)[number];

const unitIcon = (unit: DayUnit): LucideIcon => (unit === 'watch' ? Clock : (unitGlyph(unit) ?? Clock));

const props = withDefaults(
    defineProps<{
        /** Route of the panel this is — every control change is a visit to it. */
        routeName: string;
        username: string;
        /** The profile's display name: the owner's rating axis and caption name them. */
        ownerName: string;
        isOwner: boolean;
        entries: ActivityEntry[];
        pagination: PageInfo | null;
        filters: ActivityFilters;
        genreOptions: string[];
        typeOptions: string[];
        /**
         * Label of the "activity" sort — each panel dates its entries its own
         * way. `null` where the panel has no date of its own beyond when the
         * row was added (favourites); the server offers no such axis there.
         */
        sortLabel?: string | null;
        /** What each day cost, per unit, keyed by day (YYYY-MM-DD). */
        dayTotals?: Record<string, Partial<Record<DayUnit, number>>>;
        /** Panels with an outcome (history) offer the completed / dropped filter. */
        withStatus?: boolean;
        withHideRated?: boolean;
        /** The axes the server offers this reader, in order. */
        sortOptions: ActivitySort[];
        /** The cards carry the owner's rating underneath instead of a date. */
        ownerRatingsShown: boolean;
        /** Whether to repeat the current/total page count below the numbered pagination. */
        showPaginationSummary?: boolean;
        /** Owner-only removal; null when the panel has nothing to remove. */
        removeLabel?: string | ((entry: ActivityEntry) => string) | null;
    }>(),
    {
        sortLabel: null,
        dayTotals: () => ({}),
        withStatus: false,
        withHideRated: true,
        showPaginationSummary: true,
        removeLabel: null,
    },
);

const emit = defineEmits<{ remove: [entry: ActivityEntry] }>();

// ---- The three mechanisms (sort / group / filter) live in GET params;
// every control change is a fresh visit, so back/refresh keeps the spot. ----

function visit(overrides: Record<string, unknown> = {}): void {
    const f = props.filters;
    const params: Record<string, unknown> = {
        group: f.group,
        sort: f.sort,
        dir: f.dir,
        q: f.q ?? undefined,
        genre: f.genre ?? undefined,
        type: f.type ?? undefined,
        status: f.status ?? undefined,
        from: f.from ?? undefined,
        to: f.to ?? undefined,
        hide_rated: f.hideRated ? 1 : undefined,
        hide_listed: f.hideListed ? 1 : undefined,
        page: undefined,
        ...overrides,
    };

    for (const key of Object.keys(params)) {
        if (params[key] === undefined || params[key] === null || params[key] === '') {
            delete params[key];
        }
    }

    router.get(route(props.routeName, { user: props.username }), params as Record<string, string>, {
        preserveState: true,
        preserveScroll: false,
    });
}

// SearchInput debounces for us; preserveState keeps the box focused across
// the visit it fires.
const searchQuery = computed<string | null>({ get: () => props.filters.q, set: (q) => visit({ q: q ?? undefined }) });

const SORT_LABELS: Record<ActivitySort, () => string> = {
    activity: () => props.sortLabel ?? trans('common.date_added'),
    added: () => trans('common.date_added'),
    my_rating: () => trans('common.my_rating'),
    owner_rating: () => trans('users.rating_of', { name: props.ownerName }),
    community: () => trans('common.community_rating'),
    title: () => trans('common.title'),
    release: () => trans('common.release_date'),
    runtime: () => trans('common.runtime'),
    completions: () => trans('users.sort_times_finished'),
};

const sortOptions = computed(() => props.sortOptions.map((value) => ({ value, label: SORT_LABELS[value]() })));

// Positions counted over every attempt, not attempts: only completions are
// counted, so the completed / dropped filter has nothing to say here.
const byCompletions = computed(() => props.filters.byCompletions);

const typeFilterOptions = computed(() => props.typeOptions.map((type) => ({ type })));

const typeFilter = computed<string | null>({ get: () => props.filters.type, set: (type) => visit({ type: type ?? undefined }) });

// A new axis starts in its natural direction (the server's default): the
// most finished first, A→Z by title — not wherever the previous axis left it.
const sortValue = computed<string>({ get: () => props.filters.sort, set: (sort) => visit({ sort, dir: undefined }) });

const sortDir = computed<'asc' | 'desc'>({ get: () => props.filters.dir, set: (dir) => visit({ dir }) });

const activeFilterCount = computed(() => {
    const f = props.filters;

    return (
        [f.genre, f.type, byCompletions.value ? null : f.status, f.from, f.to].filter((value) => value !== null).length +
        [f.hideRated, f.hideListed].filter(Boolean).length
    );
});

function clearFilters(): void {
    visit({
        genre: undefined,
        type: undefined,
        status: undefined,
        from: undefined,
        to: undefined,
        hide_rated: undefined,
        hide_listed: undefined,
    });
}

// ---- Day groups (server-computed keys, so grouping matches pagination) ----

// Entries without a date share the group under the empty day, which the server sends last.
const dayGroups = computed(() => {
    const groups = new Map<string, ActivityEntry[]>();

    for (const entry of props.entries) {
        const day = entry.day ?? '';
        groups.set(day, [...(groups.get(day) ?? []), entry]);
    }

    return [...groups.entries()].map(([day, dayEntries]) => ({ day, entries: dayEntries }));
});

// Day heading segments. The counters read themselves ("285 pages"); the two
// time segments need a label to tell watching from playing.
const daySegments = computed(() => {
    const segments: Record<string, { unit: DayUnit; icon: LucideIcon; label: string | null; text: string }[]> = {};

    for (const [day, totals] of Object.entries(props.dayTotals)) {
        segments[day] = DAY_UNITS.filter((unit) => (totals[unit] ?? 0) > 0).map((unit) => ({
            unit,
            icon: unitIcon(unit),
            label: unit === 'watch' ? trans('common.time_watched') : unit === 'minutes' ? trans('users.playtime') : null,
            text: unitTotal(unit, totals[unit] ?? 0),
        }));
    }

    return segments;
});

function unitTotal(unit: DayUnit, amount: number): string {
    switch (unit) {
        case 'pages':
            return countLabel('common.count_page', amount);
        case 'chapters':
            return countLabel('common.count_chapter', amount);
        case 'issues':
            return countLabel('common.count_issue', amount);
        default:
            return formatRuntime(amount) ?? '';
    }
}

// ---- Card context ----

function subtitle(entry: ActivityEntry): string | null {
    return showTitleOf(entry.media);
}
</script>

<template>
    <!-- Toolbar: search + sorting + filters on the left, grouping on the
         right. It is the shared band, so it runs the full width and brings its
         own container — the panel's own results open in the one below it. -->
    <PageToolbar
        variant="band"
        :count="pagination ? countLabel('common.count_item', pagination.total) : null"
        :filter-count="activeFilterCount"
        @clear-filters="clearFilters"
    >
        <template #search>
            <SearchInput v-model="searchQuery" />
        </template>

        <template #filters>
            <TypeFilter v-model="typeFilter" :options="typeFilterOptions" :labelled="true" />

            <label v-if="genreOptions.length > 0" class="flex flex-col gap-1.5">
                <span class="text-ink-muted text-base font-bold">{{ trans('common.genre') }}</span>
                <select
                    data-toolbar-control
                    :value="filters.genre ?? ''"
                    :class="SELECT_CLASS"
                    @change="visit({ genre: ($event.target as HTMLSelectElement).value })"
                >
                    <option value="">{{ trans('common.all') }}</option>
                    <option v-for="genre in genreOptions" :key="genre" :value="genre">{{ genre }}</option>
                </select>
            </label>

            <!-- Completed vs dropped attempts; in-progress is its own panel. -->
            <label v-if="withStatus && !byCompletions" class="flex flex-col gap-1.5">
                <span class="text-ink-muted text-base font-bold">{{ trans('common.status') }}</span>
                <select
                    data-toolbar-control
                    :value="filters.status ?? ''"
                    :class="SELECT_CLASS"
                    @change="visit({ status: ($event.target as HTMLSelectElement).value })"
                >
                    <option value="">{{ trans('common.all') }}</option>
                    <option value="completed">{{ trans('common.completed') }}</option>
                    <option value="dropped">{{ trans('common.dropped') }}</option>
                </select>
            </label>

            <FilterDateField :label="trans('common.date_from')" :value="filters.from ?? null" @commit="(from) => visit({ from: from ?? '' })" />
            <FilterDateField :label="trans('common.date_to')" :value="filters.to ?? null" @commit="(to) => visit({ to: to ?? '' })" />

            <div class="flex flex-wrap items-center gap-4 pb-1">
                <label v-if="withHideRated" class="text-ink-secondary flex cursor-pointer items-center gap-2 text-base font-semibold">
                    <input
                        type="checkbox"
                        class="accent-brand size-4"
                        :checked="filters.hideRated"
                        @change="visit({ hide_rated: filters.hideRated ? undefined : 1 })"
                    />
                    {{ isOwner ? trans('common.hide_rated') : trans('users.hide_rated_by_me') }}
                </label>
                <label class="text-ink-secondary flex cursor-pointer items-center gap-2 text-base font-semibold">
                    <input
                        type="checkbox"
                        class="accent-brand size-4"
                        :checked="filters.hideListed"
                        @change="visit({ hide_listed: filters.hideListed ? undefined : 1 })"
                    />
                    {{ isOwner ? trans('users.hide_listed') : trans('users.hide_on_my_lists') }}
                </label>
            </div>
        </template>

        <template #sort>
            <SortControl v-if="filters.group === 'grid'" v-model:sort="sortValue" v-model:dir="sortDir" :options="sortOptions" />
        </template>

        <template #view>
            <div data-toolbar-control class="border-line bg-surface flex h-10 items-center rounded-lg border p-1">
                <button
                    type="button"
                    class="flex h-full items-center gap-2 rounded-md px-3 text-base font-semibold transition-colors duration-150"
                    :class="filters.group === 'day' ? 'bg-brand text-on-accent' : 'text-ink-muted hover:text-ink'"
                    :aria-pressed="filters.group === 'day'"
                    @click="filters.group !== 'day' && visit({ group: 'day' })"
                >
                    <CalendarDays class="size-4" />
                    {{ trans('users.grouped_by_day') }}
                </button>
                <button
                    type="button"
                    class="flex h-full items-center gap-2 rounded-md px-3 text-base font-semibold transition-colors duration-150"
                    :class="filters.group === 'grid' ? 'bg-brand text-on-accent' : 'text-ink-muted hover:text-ink'"
                    :aria-pressed="filters.group === 'grid'"
                    @click="filters.group !== 'grid' && visit({ group: 'grid' })"
                >
                    <LayoutGrid class="size-4" />
                    {{ trans('users.grid') }}
                </button>
            </div>
        </template>
    </PageToolbar>

    <!-- The results open in the page's own container, below the band. -->
    <div class="max-w-content mx-auto w-full flex-1 px-4 pb-20 md:px-10">
        <!-- Empty state -->
        <EmptyState
            v-if="entries.length === 0"
            :message="emptyResults({ q: filters.q, filtered: activeFilterCount > 0 }, trans('common.nothing_here_yet'))"
        />

        <div v-else data-results tabindex="-1" class="outline-none">
            <div v-for="group in filters.group === 'day' ? dayGroups : [{ day: null, entries }]" :key="group.day ?? 'grid'" class="mb-10">
                <!-- The rule runs under the whole heading, setting the date and
                     the day's totals apart from their cards. -->
                <div
                    v-if="group.day !== null"
                    class="border-line-subtle/40 mb-5 flex flex-col items-start gap-x-4 gap-y-2 border-b pb-3 sm:flex-row sm:items-center sm:justify-between"
                >
                    <h2 class="text-ink text-lg font-semibold">{{ group.day === '' ? trans('common.date_unknown') : formatDayKey(group.day) }}</h2>
                    <div class="text-ink-muted flex w-full flex-wrap items-center gap-x-4 gap-y-1 text-sm font-semibold sm:w-auto">
                        <span
                            v-for="segment in daySegments[group.day] ?? []"
                            :key="segment.unit"
                            v-tooltip="segment.label"
                            :tabindex="segment.label ? 0 : undefined"
                            class="flex items-center gap-1.5 rounded-sm"
                            :class="HINT_STOP_CLASS"
                        >
                            <component :is="segment.icon" class="size-4" aria-hidden="true" />
                            <span v-if="segment.label" class="sr-only">{{ segment.label }}:</span>
                            {{ segment.text }}
                        </span>
                    </div>
                </div>
                <MediaGrid>
                    <div v-for="entry in group.entries" :key="entry.id ?? `${entry.media.type}-${entry.media.ref}`" class="flex flex-col">
                        <MediaCard :media="entry.media" :subtitle="subtitle(entry)" :corner-badge="leafCode(entry.media)" />
                        <ActivityCaption
                            :entry="entry"
                            :owner-name="ownerName"
                            :is-owner="isOwner"
                            :owner-rating-shown="ownerRatingsShown"
                            :remove-label="typeof removeLabel === 'function' ? removeLabel(entry) : removeLabel"
                            @remove="emit('remove', entry)"
                        />
                    </div>
                </MediaGrid>
            </div>

            <!-- Pagination: visible page numbers and totals -->
            <div v-if="pagination && pagination.totalPages > 1" class="mt-6 flex flex-col items-center gap-2">
                <Pagination :current-page="pagination.currentPage" :total-pages="pagination.totalPages" @goto="(page) => visit({ page })" />
                <span v-if="showPaginationSummary" class="text-ink-faint text-sm">
                    {{
                        trans('common.page_current_of_total', {
                            current: formatNumber(pagination.currentPage),
                            total: formatNumber(pagination.totalPages),
                        })
                    }}
                </span>
            </div>
        </div>
    </div>
</template>
