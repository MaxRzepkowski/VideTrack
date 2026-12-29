<script setup lang="ts">
import ComicCreators from '@/components/media/ComicCreators.vue';
import ComicOverviewText from '@/components/media/ComicOverviewText.vue';
import ComicIssues from '@/components/media/ComicIssues.vue';
import MediaHero from '@/components/media/MediaHero.vue';
import MediaStatusPanel from '@/components/media/MediaStatusPanel.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import RecentlyViewed from '@/components/media/RecentlyViewed.vue';
import RelatedTitles from '@/components/media/RelatedTitles.vue';
import StickyActionsPanel from '@/components/media/StickyActionsPanel.vue';
import TitlePageLayout from '@/components/media/TitlePageLayout.vue';
import WatchNextPanel from '@/components/media/WatchNextPanel.vue';
import { useReloadAfterWrites } from '@/composables/useReloadAfterWrites';
import { countLabel } from '@/lib/counts';
import { plainCredits } from '@/lib/creators';
import { formatNumber } from '@/lib/format';
import type { ComicExtra } from '@/types/extras';
import type { IssuePage } from '@/types/generated';
import type { DetailRow, MediaDetails, MediaSummary, TitleTie } from '@/types/media';
import { Head } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';

const props = defineProps<{
    comic: MediaDetails<ComicExtra>;
    issuePage?: IssuePage | null;
    recentlyViewed?: MediaSummary[];
    fromLibrary?: boolean;
    removedAtSource?: boolean;
    otherMedia?: TitleTie[];
}>();

useReloadAfterWrites(['userStates']);

const creators = computed(() => props.comic.extra.creators ?? []);

// Only use the short byline when the series has no detailed credits.
const creatorPeople = computed(() => (props.comic.extra.creatorGroups ? [] : plainCredits(creators.value, trans('media.creator'))));

const publisher = computed(() => props.comic.extra.publisher ?? null);

const issues = computed(() => props.comic.extra.issues ?? null);

const chips = computed(() =>
    [publisher.value, issues.value !== null ? countLabel('common.count_issue', issues.value) : null].filter((c): c is string => c !== null),
);

const detailRows = computed<DetailRow[]>(() => [
    { label: trans('media.first_issue_year'), value: props.comic.year !== null ? String(props.comic.year) : null },
    { label: trans('media.publisher'), value: publisher.value },
    { label: trans('media.creators'), value: creators.value.join(', ') || null },
    { label: trans('media.issues'), value: issues.value !== null ? formatNumber(issues.value) : null },
]);
</script>

<template>
    <Head :title="comic.title" />

    <TitlePageLayout :from-library="fromLibrary" :removed-at-source="removedAtSource" content-class="pb-20">
        <template #hero>
            <!-- Comic volumes have no backdrops and ComicVine serves no cover
                 color — a deep tint of the comic type color keeps the hero from
                 going flat. -->
            <MediaHero :backdrop-path="comic.backdropPath" color="var(--color-media-comic-shade)" :videos="comic.videos" />
        </template>

        <template #header>
            <MediaTitleHeader :details="comic" :chips="chips" :detail-rows="detailRows" />
        </template>

        <template #panels>
            <MediaStatusPanel :media="comic" />
            <StickyActionsPanel :media="comic" />
            <WatchNextPanel :media="comic" />
        </template>

        <OverviewSection :overview="comic.overview" :people="creatorPeople">
            <ComicOverviewText v-if="comic.extra.overviewParts?.length" :parts="comic.extra.overviewParts" />
        </OverviewSection>
        <ComicCreators v-if="comic.extra.creatorGroups" :groups="comic.extra.creatorGroups" />

        <template #below>
            <ComicIssues v-if="issuePage" :comic="comic" :issues="issuePage" />
            <RelatedTitles :titles="otherMedia ?? []" :heading="trans('media.in_other_media')" />
            <RecentlyViewed
                class="pt-16 md:pt-32"
                :title="comic.title"
                :type="comic.type"
                :backdrop-path="comic.backdropPath"
                color="var(--color-media-comic-shade)"
                :items="recentlyViewed ?? []"
            />
        </template>
    </TitlePageLayout>
</template>
