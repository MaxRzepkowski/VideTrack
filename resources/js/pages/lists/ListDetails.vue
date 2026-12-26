<script setup lang="ts">
import { cursorAfterRemoval } from '@/lib/removalFocus';
import { scrollMotion } from '@/lib/motion';
import EmptyState from '@/components/EmptyState.vue';
import CollectionFacts from '@/components/lists/CollectionFacts.vue';
import CollectionSeriesLinks from '@/components/lists/CollectionSeriesLinks.vue';
import ListBrowseToolbar from '@/components/lists/ListBrowseToolbar.vue';
import ListHeaderActions from '@/components/lists/ListHeaderActions.vue';
import ListStatistics from '@/components/lists/ListStatistics.vue';
import CastSection from '@/components/media/CastSection.vue';
import CollectionRatingsSection from '@/components/media/CollectionRatingsSection.vue';
import CreatorCard from '@/components/media/CreatorCard.vue';
import MediaCard from '@/components/media/MediaCard.vue';
import MediaGrid from '@/components/media/MediaGrid.vue';
import PhotosSection from '@/components/media/PhotosSection.vue';
import PosterArt from '@/components/media/PosterArt.vue';
import PageHeader from '@/components/PageHeader.vue';
import PageMasthead from '@/components/PageMasthead.vue';
import Pagination from '@/components/Pagination.vue';
import ReorderControls from '@/components/ReorderControls.vue';
import { useListActions } from '@/composables/useListActions';
import { useListMoves } from '@/composables/useListMoves';
import { useReloadAfterWrites } from '@/composables/useReloadAfterWrites';
import AppLayout from '@/layouts/AppLayout.vue';
import { leafCode, showTitleOf } from '@/lib/badges';
import { countLabel } from '@/lib/counts';
import { creatorOf } from '@/lib/creators';
import { emptyResults } from '@/lib/emptyResults';
import { formatTimestampDate, formatTotalRuntime, getInitials } from '@/lib/format';
import { listBrowseParams, type ListBrowseParams } from '@/lib/lists';
import { posterGridClass } from '@/lib/ui';
import type { CollectionCredit, CollectionOverview, ListBrowse, MediaSummary } from '@/types/generated';
import type { ListDetailsData, ListItemEntry, ListStatisticsData } from '@/types/media';
import type { PageInfo } from '@/types/pagination';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Globe, GripVertical, Lock, X } from '@lucide/vue';
import { computed, ref } from 'vue';

const props = defineProps<{
    list: ListDetailsData;
    /** One page of the positions, as `filters` browse them. */
    items: ListItemEntry[];
    pagination: PageInfo;
    /** How many positions come before this page. */
    offset: number;
    /** How many positions the list holds, whatever the controls leave in view. */
    itemCount: number;
    filters: ListBrowse;
    typeOptions: string[];
    genreOptions: string[];
    /** Deferred: over the whole list, so it arrives after the page. */
    stats?: ListStatisticsData;
    /** The saga as a whole; null for a list a user typed out. */
    collectionOverview: CollectionOverview | null;
    /** Every part of a collection, for its rating arc; null for a list a user typed out. */
    collectionParts: MediaSummary[] | null;
}>();

// Positions, their counts and the statistics follow what is done to them.
useReloadAfterWrites(['items', 'pagination', 'offset', 'itemCount', 'typeOptions', 'genreOptions', 'stats', 'userStates', 'collectionParts']);

const page = usePage();
const lists = useListActions();

const title = computed(() => props.list.displayTitle);

// The rating grid is a collection-only overview (a franchise's quality arc);
// plain user lists mix types and orderings, so it stays off there.
const isCollection = computed(() => props.list.collection !== null);

// Under a person in the collection's cast: in how many of its movies.
function filmCount(credit: CollectionCredit): string {
    return countLabel('common.count_movie', credit.titleCount);
}

const listTop = ref<HTMLElement | null>(null);

// The server searches, filters, sorts and pages, so every control is a visit
// to the address with its new value; a new view starts on its first page.
// The scroll stays where it is, but a new page brings the grid's top in view.
function browse(changes: ListBrowseParams, onLanded?: () => void): void {
    router.get(page.url.replace(/\?.*$/, ''), listBrowseParams(props.filters, { page: undefined, ...changes }), {
        preserveState: true,
        preserveScroll: true,
        onSuccess: onLanded,
    });
}

function goToPage(next: number): void {
    browse({ page: next }, () => listTop.value?.scrollIntoView({ behavior: scrollMotion(), block: 'start' }));
}

// Edit mode: the whole list in its manual order, a page at a time, with the move controls.
const editing = computed<boolean>({ get: () => props.filters.editing, set: (on) => browse({ edit: on ? 1 : undefined }) });

const { dragId, startDrag, endDrag, dropOn, move, moveToEdge, isFirst, isLast } = useListMoves(
    () => ({ ids: props.items.map((item) => item.id), offset: props.offset, total: props.pagination.total }),
    (id, place) => void lists.moveItem(props.list.id, id, place),
);

// ---- Card context ----

// A season or an episode names the show it belongs to.
function subtitle(item: ListItemEntry): string | null {
    return showTitleOf(item.media);
}

// The line under a card: whatever the active sort ordered by, spelled out, so
// the sequence is readable rather than taken on trust. Only the axes whose
// value is not already on the card carry one.
function cardMeta(item: ListItemEntry): string | null {
    if (props.filters.sort === 'added') {
        return formatTimestampDate(item.addedAt);
    }

    return props.filters.sort === 'total_runtime' ? formatTotalRuntime(item.media.totalRuntime) : null;
}

// The row is reserved for the whole page as soon as one card fills it, so the
// cards that have nothing to say there stay level with the rest.
const showsCardMeta = computed(() => !props.filters.editing && props.items.some((item) => cardMeta(item) !== null));

// The entry leaves the grid with the answer, not ahead of it; a second click
// before then finds it gone and sends nothing.
function removeItem(id: number, event: MouseEvent): void {
    // The cursor goes on to the next card's own remove, not to the top of the page with the card removed.
    const after = cursorAfterRemoval(event.currentTarget as Element, '[data-list-position]', (row) => row.querySelector('[data-remove]'));

    void lists.removeItem(props.list.id, () => (props.items.some((item) => item.id === id) ? id : null)).then((landed) => landed && after());
}
</script>

<template>
    <AppLayout>
        <Head :title="title" />

        <PageMasthead>
            <!-- The same compact header the user panels wear, with the list's
                 own identity: its title and its author. -->
            <PageHeader :title="title">
                <template v-if="collectionOverview && list.collection" #title-badge>
                    <CollectionFacts :overview="collectionOverview" :collection="list.collection" :part-type="collectionParts?.[0]?.type ?? null" />
                </template>

                <template #meta>
                    <Link
                        v-if="list.owner"
                        :href="route('users.show', { user: list.owner.username })"
                        class="group border-line bg-surface flex h-9 items-center gap-2 rounded-full border py-1 pr-3.5 pl-1"
                    >
                        <div
                            class="from-brand to-brand-strong text-initials text-on-accent flex size-7 shrink-0 items-center justify-center overflow-hidden rounded-full bg-gradient-to-br font-bold"
                        >
                            <img
                                v-if="list.owner.avatar"
                                :src="list.owner.avatar"
                                alt=""
                                width="28"
                                height="28"
                                loading="lazy"
                                class="h-full w-full object-cover"
                            />
                            <span v-else aria-hidden="true">{{ getInitials(list.owner.name) }}</span>
                        </div>
                        <span class="text-ink-muted group-hover:text-ink text-base font-semibold transition-colors duration-150">{{
                            list.owner.name
                        }}</span>
                    </Link>
                    <!-- Ownerless system list (provider collection): authored by the instance. -->
                    <div v-else class="border-line bg-surface flex h-9 items-center gap-2 rounded-full border py-1 pr-3.5 pl-1">
                        <div
                            class="from-brand to-brand-strong text-initials text-on-accent flex size-7 shrink-0 items-center justify-center rounded-full bg-gradient-to-br font-bold"
                            aria-hidden="true"
                        >
                            V
                        </div>
                        <span class="text-ink-muted text-base font-semibold">VideTrack</span>
                    </div>
                    <span
                        class="border-line bg-surface text-ink-muted flex h-9 items-center gap-1.5 rounded-full border px-3.5 text-base font-semibold"
                    >
                        <Globe v-if="list.isPublic" class="size-3.5" :stroke-width="2.5" />
                        <Lock v-else class="size-3.5" :stroke-width="2.5" />
                        {{ list.isPublic ? trans('lists.public') : trans('common.private') }}
                    </span>
                </template>

                <template #actions>
                    <ListHeaderActions v-model:editing="editing" :list="list" :item-count="itemCount" :filters="filters" :shown="pagination.total" />
                </template>

                <template #nav>
                    <div class="pb-6">
                        <p v-if="list.description" class="text-ink-muted max-w-reading-lg m-0 mb-5 text-base">{{ list.description }}</p>
                        <!-- A series names the series above it and the ones under it, as its provider does. -->
                        <CollectionSeriesLinks
                            v-if="list.collection && list.collectionRelations"
                            :provider="list.collection.provider"
                            :relations="list.collectionRelations"
                        />
                        <!-- Held at its height while it is on its way, so the grid does not jump when it lands. -->
                        <div class="min-h-6">
                            <ListStatistics v-if="stats" :stats="stats" />
                        </div>
                    </div>
                </template>
            </PageHeader>
        </PageMasthead>

        <ListBrowseToolbar
            :filters="filters"
            :type-options="typeOptions"
            :genre-options="genreOptions"
            :item-count="itemCount"
            :shown="pagination.total"
            @browse="browse"
        />

        <!-- Plain element for the scroll anchor: a ref on the component would
             hand back an instance, not something to scroll to. It rides on the
             results; the page's scroll padding keeps it clear of the header and
             the band above them. -->
        <div ref="listTop" data-results tabindex="-1" class="max-w-content mx-auto w-full flex-1 px-4 pb-20 outline-none md:px-10">
            <EmptyState v-if="itemCount === 0" :message="trans('lists.this_list_is_empty')" />

            <!-- Edit mode: the manual order, a page at a time; every card moves and goes. -->
            <!-- Reorder/remove animate: FLIP slides the survivors into place. -->
            <TransitionGroup v-else-if="filters.editing" tag="div" name="reorder" :class="posterGridClass()">
                <div
                    v-for="item in items"
                    :key="item.id"
                    data-list-position
                    draggable="true"
                    class="flex flex-col"
                    :class="{ 'opacity-40': dragId === item.id }"
                    @dragstart="startDrag(item.id)"
                    @dragend="endDrag"
                    @dragover.prevent
                    @drop.prevent="dropOn(item.id)"
                >
                    <div class="border-line-subtle bg-surface ring-brand/40 xs:rounded-2xl flex flex-col overflow-hidden rounded-xl border ring-2">
                        <PosterArt :media="item.media" :corner-badge="leafCode(item.media)" class="cursor-grab">
                            <div class="bg-scrim/25 absolute inset-0 flex items-start justify-between p-2">
                                <div class="text-ink-secondary bg-scrim/70 flex size-7 items-center justify-center rounded-md">
                                    <GripVertical class="size-3.5" />
                                </div>
                                <button
                                    v-tooltip="trans('lists.remove_from_list')"
                                    :aria-label="
                                        trans('common.action_on_title', { action: trans('lists.remove_from_list'), title: item.media.title })
                                    "
                                    data-remove
                                    type="button"
                                    class="text-danger hover:bg-danger hover:text-danger-surface bg-scrim/70 flex size-7 items-center justify-center rounded-md transition-colors duration-150"
                                    @click="removeItem(item.id, $event)"
                                >
                                    <X class="size-3.5" :stroke-width="2.4" />
                                </button>
                            </div>
                            <ReorderControls
                                :first="isFirst(item.id)"
                                :last="isLast(item.id)"
                                @move="(delta) => move(item.id, delta)"
                                @edge="(edge) => moveToEdge(item.id, edge)"
                            />
                        </PosterArt>
                        <div class="p-3 text-center">
                            <div v-tooltip.truncated="item.media.title" class="text-ink truncate text-base font-bold">{{ item.media.title }}</div>
                        </div>
                    </div>
                </div>
            </TransitionGroup>

            <!-- The list has positions, so the search or the filters left none of them. -->
            <EmptyState v-else-if="items.length === 0" :message="emptyResults({ q: filters.q, filtered: true }, trans('lists.this_list_is_empty'))" />

            <!-- View mode: full action cards -->
            <MediaGrid v-else>
                <template v-for="item in items" :key="item.id">
                    <!-- People carry no watched / rating / list state — a
                         portrait card instead of the action-bar card. -->
                    <div class="flex flex-col">
                        <CreatorCard v-if="creatorOf(item.media)" :media="item.media" />
                        <MediaCard v-else :media="item.media" :subtitle="subtitle(item)" :corner-badge="leafCode(item.media)" />
                        <!-- Under the card, not on it: what the active sort
                             ordered by. Once one card carries the line every
                             card holds its row — a person has no runtime, and
                             the grid must not step around them. -->
                        <div v-if="showsCardMeta" class="text-ink-faint mt-2 min-h-5 text-center text-sm font-semibold">{{ cardMeta(item) }}</div>
                    </div>
                </template>
            </MediaGrid>

            <Pagination
                v-if="items.length > 0"
                :current-page="pagination.currentPage"
                :total-pages="pagination.totalPages"
                class="mt-10"
                @goto="goToPage"
            />

            <!-- The people the saga keeps coming back to, the whole width: a
                 title's page has the cast in its narrow column, a collection
                 has no column beside its grid. -->
            <CastSection
                v-if="collectionOverview"
                :cast="collectionOverview.cast"
                :crew="collectionOverview.crew"
                :caption="filmCount"
                class="mt-10"
            />

            <!-- Collection quality arc (community ratings); hidden for plain lists -->
            <CollectionRatingsSection v-if="isCollection && collectionParts" :parts="collectionParts" class="mt-10" />

            <!-- The saga's gallery, the section a title's page carries. A list
                 a user typed out has no images of its own, so it renders
                 nothing — which is what keeps the two pages one page. -->
            <PhotosSection :backdrops="list.backdrops" :posters="list.posters" class="mt-10" />
        </div>
    </AppLayout>
</template>
