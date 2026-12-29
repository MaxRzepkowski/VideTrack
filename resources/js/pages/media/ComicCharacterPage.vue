<script setup lang="ts">
import Pagination from '@/components/Pagination.vue';
import SectionHeading from '@/components/SectionHeading.vue';
import CharacterChapters from '@/components/media/CharacterChapters.vue';
import CharacterConnections from '@/components/media/CharacterConnections.vue';
import MediaCard from '@/components/media/MediaCard.vue';
import MediaCardSkeleton from '@/components/media/MediaCardSkeleton.vue';
import MediaGrid from '@/components/media/MediaGrid.vue';
import SortControl from '@/components/SortControl.vue';
import { byRelease, byTitle } from '@/lib/titleSort';
import { leafCode } from '@/lib/badges';
import DetailsModal from '@/components/media/DetailsModal.vue';
import PhotosSection from '@/components/media/PhotosSection.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatNumber, formatReleaseDate, withCount } from '@/lib/format';
import type { ComicCharacter, IssueCredit, MediaSummary } from '@/types/generated';
import { Head, Link, router } from '@inertiajs/vue3';
import { User } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useTemplateRef, watch } from 'vue';

const props = defineProps<{ character: ComicCharacter; cards?: Record<string, MediaSummary> }>();
const results = useTemplateRef('results');

const realName = computed(() => ({ label: trans('media.character_identity'), value: props.character.realName }));
const publisher = computed(() => ({ label: trans('media.publisher'), value: props.character.publisher }));
const facts = computed(() =>
    [
        realName.value,
        { label: trans('media.born'), value: props.character.birth },
        publisher.value,
        { label: trans('media.character_origin'), value: props.character.origin },
    ].filter((fact) => fact.value),
);
const details = computed(() => [realName.value, publisher.value].filter((fact) => fact.value));

const expanded = ref(new Set<string>());
const groups = computed(() =>
    [
        { label: trans('media.creators'), names: props.character.creators, limit: 4 },
        { label: trans('media.character_powers'), names: props.character.powers, limit: 6 },
        { label: trans('media.issue_teams'), names: props.character.teams, limit: 4 },
        { label: trans('media.issue_arcs'), names: props.character.arcs, limit: 3 },
        { label: trans('media.also_known_as'), names: props.character.aliases, limit: 5 },
    ].filter((group) => group.names.length),
);

function toggle(label: string): void {
    if (expanded.value.has(label)) expanded.value.delete(label);
    else expanded.value.add(label);
}

const sort = ref('source');
const dir = ref<'asc' | 'desc'>('desc');
const sorts = computed(() => [
    { value: 'source', label: trans('media.catalog_order') },
    { value: 'release', label: trans('common.release_date') },
    { value: 'title', label: trans('common.title') },
]);
watch(sort, () => {
    dir.value = sort.value === 'title' ? 'asc' : 'desc';
});
const appearances = computed(() => {
    const items = props.character.appearances.map((issue) => ({ issue, card: props.cards?.['issue:' + issue.ref] }));
    if (sort.value === 'source') return dir.value === 'asc' ? items.reverse() : items;
    const compare = sort.value === 'title' ? byTitle : byRelease;
    return items.sort((a, b) => {
        if (!a.card || !b.card) return Number(!!b.card) - Number(!!a.card);
        return (dir.value === 'asc' ? 1 : -1) * compare(a.card, b.card);
    });
});

function issueName(issue: IssueCredit): string {
    return issue.name || trans('media.unnamed_issue', { id: issue.ref ?? '' });
}

function show(page: number): void {
    router.get(
        route('characters.details', { ref: props.character.ref }),
        { page },
        {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                results.value?.scrollIntoView({ block: 'start' });
            },
        },
    );
}
</script>

<template>
    <AppLayout>
        <Head :title="character.name" />
        <div class="max-w-content @container/profile mx-auto w-full flex-1 space-y-10 px-4 pt-8 pb-20 md:px-10">
            <div
                class="grid min-w-0 items-start gap-y-5 @min-[42rem]/profile:grid-cols-[16rem_minmax(0,1fr)] @min-[42rem]/profile:grid-rows-[auto_1fr] @min-[42rem]/profile:gap-x-8 @min-[56rem]/profile:grid-cols-[20rem_minmax(0,1fr)] @min-[56rem]/profile:gap-x-12"
            >
                <div class="flex flex-wrap items-center gap-3 @min-[42rem]/profile:col-start-2 @min-[42rem]/profile:row-start-1">
                    <h1 class="text-hero m-0 leading-tight font-semibold wrap-anywhere">{{ character.name }}</h1>
                    <DetailsModal
                        v-if="details.length || character.series.length || character.movies.length || Object.keys(character.externalLinks).length"
                        :title="trans('media.details')"
                        :rows="details"
                        :links="character.externalLinks"
                    >
                        <div v-if="character.series.length">
                            <h3 class="text-ink-muted mb-2 text-base font-medium">{{ trans('common.comics') }}</h3>
                            <p class="text-ink text-base wrap-anywhere">
                                <template v-for="(series, index) in character.series" :key="series.ref ?? series.name">
                                    <template v-if="index">, </template
                                    ><Link
                                        v-if="series.ref"
                                        :href="route('title.details', { type: 'comic', ref: series.ref })"
                                        class="text-brand-soft underline underline-offset-2"
                                        >{{ series.name }}</Link
                                    ><template v-else>{{ series.name }}</template>
                                </template>
                            </p>
                        </div>
                        <div v-if="character.movies.length">
                            <h3 class="text-ink-muted mb-2 text-base font-medium">
                                {{ withCount(trans('common.movies'), character.movies.length) }}
                            </h3>
                            <ul class="text-ink grid gap-x-6 gap-y-2 text-base wrap-anywhere sm:grid-cols-2">
                                <li v-for="(movie, index) in character.movies" :key="index">{{ movie }}</li>
                            </ul>
                        </div>
                    </DetailsModal>
                </div>
                <div
                    class="bg-surface border-line-subtle mx-auto w-full max-w-sm overflow-hidden rounded-2xl border @min-[42rem]/profile:row-span-2 @min-[42rem]/profile:max-w-none"
                >
                    <div class="bg-surface-raised relative flex aspect-2/3 items-center justify-center">
                        <img
                            v-if="character.portrait"
                            :src="character.portrait"
                            :alt="character.name"
                            width="500"
                            height="750"
                            loading="lazy"
                            class="absolute inset-0 h-full w-full object-cover"
                        />
                        <User v-else class="text-ink-muted size-16" />
                    </div>
                    <PhotosSection
                        v-if="character.photos.length"
                        :posters="character.photos"
                        :posters-label="trans('media.photos')"
                        :backdrops="[]"
                        trigger="bar"
                    />
                    <dl
                        v-if="facts.length || character.debut || groups.length"
                        class="text-ink-secondary [&_dt]:text-ink-muted space-y-4 p-4 text-base leading-relaxed wrap-anywhere [&_dt]:mb-0.5 [&_dt]:font-medium"
                    >
                        <div v-for="fact in facts" :key="fact.label">
                            <dt>{{ fact.label }}</dt>
                            <dd class="text-ink font-semibold">{{ fact.value }}</dd>
                        </div>
                        <div v-if="character.debut">
                            <dt>{{ trans('media.character_debut') }}</dt>
                            <dd>
                                <Link
                                    class="text-brand-soft font-semibold underline underline-offset-2"
                                    :href="route('issue.link', { issue: character.debut.ref })"
                                    >{{ issueName(character.debut) }}</Link
                                >
                            </dd>
                        </div>
                        <div v-for="group in groups" :key="group.label">
                            <dt>{{ group.label }}</dt>
                            <dd>
                                {{ (expanded.has(group.label) ? group.names : group.names.slice(0, group.limit)).join(', ') }}
                                <button
                                    v-if="group.names.length > group.limit"
                                    type="button"
                                    class="text-brand-soft ml-1 min-h-6 font-semibold underline underline-offset-2"
                                    :aria-expanded="expanded.has(group.label)"
                                    @click="toggle(group.label)"
                                >
                                    {{ expanded.has(group.label) ? trans('media.show_less') : '+' + formatNumber(group.names.length - group.limit) }}
                                    <span class="sr-only">{{ ' ' + group.label }}</span>
                                </button>
                            </dd>
                        </div>
                    </dl>
                </div>
                <CharacterChapters :summary="character.summary" :sections="character.sections" :illustrations="character.illustrations" />
            </div>

            <CharacterConnections :friends="character.friends" :enemies="character.enemies" />

            <section v-if="character.total" ref="results" data-results tabindex="-1" class="scroll-mt-24">
                <SectionHeading :title="trans('media.character_appearances')">
                    <div v-if="Object.keys(cards ?? {}).length > 1" class="flex flex-wrap items-center gap-3">
                        <span v-if="character.pages > 1" class="text-ink-muted text-base">{{ trans('media.sort_current_page') }}</span>
                        <SortControl v-model:sort="sort" v-model:dir="dir" :options="sorts" />
                    </div>
                    <template #badge
                        ><span class="text-ink-muted text-base">{{ formatNumber(character.total) }}</span></template
                    >
                </SectionHeading>
                <MediaGrid>
                    <div v-for="{ issue, card } in appearances" :key="issue.ref ?? issue.name" class="min-w-0">
                        <MediaCardSkeleton v-if="cards === undefined" />
                        <MediaCard
                            v-else-if="card"
                            :media="card"
                            :corner-badge="leafCode(card)"
                            :subtitle="formatReleaseDate(typeof card.extra.coverDate === 'string' ? card.extra.coverDate : null, 'month')"
                            :show-type-badge="false"
                        />
                        <Link v-else :href="route('issue.link', { issue: issue.ref })" class="text-brand-soft underline underline-offset-2">{{
                            issueName(issue)
                        }}</Link>
                    </div>
                </MediaGrid>
                <Pagination compact class="mt-8" :current-page="character.page" :total-pages="character.pages" @goto="show" />
            </section>
        </div>
    </AppLayout>
</template>
