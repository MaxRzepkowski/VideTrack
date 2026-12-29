<script setup lang="ts">
import SectionHeading from '@/components/SectionHeading.vue';
import ComicOverviewText from '@/components/media/ComicOverviewText.vue';
import MediaHero from '@/components/media/MediaHero.vue';
import MediaStatusPanel from '@/components/media/MediaStatusPanel.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import NeighbourArrow from '@/components/media/NeighbourArrow.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import PhotosSection from '@/components/media/PhotosSection.vue';
import StickyActionsPanel from '@/components/media/StickyActionsPanel.vue';
import TitlePageLayout from '@/components/media/TitlePageLayout.vue';
import { useIssueCovers } from '@/composables/useIssueCovers';
import { leafCode } from '@/lib/badges';
import { plainCredits } from '@/lib/creators';
import { formatCalendarDate, formatReleaseDate } from '@/lib/format';
import { issuePlace } from '@/lib/hierarchy';
import { mediaUrl } from '@/lib/urls';
import type { ComicTextPart, IssueCredit, IssueCredits, IssueEntry } from '@/types/generated';
import type { DetailRow, MediaDetails, MediaSummary } from '@/types/media';
import { Head, Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watchEffect } from 'vue';

const props = defineProps<{
    comic: MediaSummary;
    issue: MediaDetails<{ credits?: IssueCredits; overviewParts?: ComicTextPart[] }>;
    fromLibrary?: boolean;
    removedAtSource?: boolean;
    previous: IssueEntry | null;
    next: IssueEntry | null;
}>();
useIssueCovers(() => [props.issue]);

// Gallery tags miss alternate covers. Check one photo at a time and keep
// the plain hero until a wide image can fill its 420px desktop height.
const backdrop = ref<string | null>(null);
watchEffect((onCleanup) => {
    backdrop.value = null;
    if (!props.issue.backdrops.length) return;

    const photos = new Set(props.issue.backdrops).values();
    const image = new Image();
    image.fetchPriority = 'low';

    function checkNext() {
        const photo = photos.next();
        if (photo.done) return;
        image.onload = () => {
            const { naturalWidth: width, naturalHeight: height } = image;
            if (width >= 1280 && height >= 420 && width / height >= 1.7) {
                backdrop.value = photo.value;
            } else {
                checkNext();
            }
        };
        image.src = photo.value;
    }

    image.onerror = checkNext;
    onCleanup(() => {
        image.onload = image.onerror = null;
        image.removeAttribute('src');
    });
    checkNext();
});

const names = (credits: IssueCredit[] = []) => credits.map((credit) => credit.name);
const extra = computed(() => props.issue.extra.credits);
const number = computed(() => (extra.value?.issueNumber ? '#' + extra.value.issueNumber : leafCode(props.issue)));
const publisher = computed(() => (typeof props.comic.extra.publisher === 'string' ? props.comic.extra.publisher : null));
const cover = computed(() => formatReleaseDate(extra.value?.coverDate ?? null, 'month'));
const sale = computed(() => formatCalendarDate(extra.value?.saleDate ?? null));
const chips = computed(() => [number.value, publisher.value, sale.value ?? cover.value, ...names(extra.value?.arcs)].filter((v): v is string => !!v));
const position = computed(() => issuePlace(props.issue.ref));
const parent = computed(() => ({
    href: mediaUrl(props.comic) + (position.value ? '?part=' + position.value.issue : ''),
    label: props.comic.year ? `${props.comic.title} (${props.comic.year})` : props.comic.title,
}));
const href = (entry: IssueEntry) => route('issue.details', { ref: props.comic.ref, issue: entry.id });
const roles: Record<string, () => string> = {
    writer: () => trans('media.writers'),
    penciler: () => trans('media.issue_pencils'),
    inker: () => trans('media.issue_inks'),
    colorist: () => trans('media.issue_colors'),
    letterer: () => trans('media.issue_letters'),
    cover: () => trans('media.issue_cover'),
    editor: () => trans('media.book_role_editor'),
    assistant: () => trans('media.issue_assistant'),
    creator: () => trans('media.creator'),
};
const people = computed(() => [
    ...plainCredits(names(extra.value?.roles.writer), trans('media.job_writer')),
    ...plainCredits(names(extra.value?.roles.penciler), trans('media.issue_pencils')),
]);
const rows = computed<DetailRow[]>(() => [
    { label: trans('media.series'), value: props.comic.title },
    { label: trans('media.issue'), value: number.value },
    { label: trans('media.publisher'), value: publisher.value },
    { label: trans('media.issue_sale'), value: sale.value },
    { label: trans('media.cover_date'), value: cover.value },
    { label: trans('media.issue_arcs'), value: names(extra.value?.arcs).join(', ') || null },
    ...Object.entries(extra.value?.roles ?? {}).map(([role, credits]) => ({
        label: Object.hasOwn(roles, role) ? (roles[role]?.() ?? role) : role,
        value: names(credits).join(', '),
    })),
    { label: trans('media.issue_teams'), value: names(extra.value?.teams).join(', ') || null },
    { label: trans('media.issue_locations'), value: names(extra.value?.locations).join(', ') || null },
    { label: trans('media.issue_objects'), value: names(extra.value?.objects).join(', ') || null },
    { label: trans('media.issue_concepts'), value: names(extra.value?.concepts).join(', ') || null },
]);
</script>
<template>
    <Head :title="number ? comic.title + ' ' + number : issue.title" />
    <TitlePageLayout :from-library="fromLibrary" :removed-at-source="removedAtSource" content-class="pb-20">
        <template #hero>
            <MediaHero :backdrop-path="backdrop" color="var(--color-media-comic-shade)" :videos="issue.videos" />
            <NeighbourArrow v-if="previous" direction="previous" :href="href(previous)" :title="previous.title" :code="'#' + previous.number" />
            <NeighbourArrow v-if="next" direction="next" :href="href(next)" :title="next.title" :code="'#' + next.number" />
        </template>
        <template #header>
            <MediaTitleHeader :details="issue" :chips="chips" :detail-rows="rows" :parent-link="parent" parent-below-chips :refreshable="false" />
        </template>
        <template #panels>
            <MediaStatusPanel :media="issue" />
            <StickyActionsPanel :media="issue" :rate-label="trans('media.issue_rating')" />
            <div v-if="previous || next" class="flex flex-wrap justify-between gap-3 2xl:hidden">
                <Link v-if="previous" :href="href(previous)" class="text-brand-soft hover:text-ink flex items-center gap-1.5 font-semibold"
                    ><ChevronLeft class="size-4" />{{ trans('media.previous_neighbour') }} #{{ previous.number }}</Link
                >
                <Link v-if="next" :href="href(next)" class="text-brand-soft hover:text-ink ml-auto flex items-center gap-1.5 font-semibold"
                    >{{ trans('media.next_neighbour') }} #{{ next.number }}<ChevronRight class="size-4"
                /></Link>
            </div>
        </template>
        <OverviewSection :overview="issue.overview" :people="people">
            <ComicOverviewText v-if="issue.extra.overviewParts?.length" :parts="issue.extra.overviewParts" />
        </OverviewSection>
        <section v-if="extra?.characters.length">
            <SectionHeading :title="trans('media.job_characters')" />
            <p class="text-ink-secondary m-0 leading-7">
                <template v-for="(person, index) in extra.characters" :key="index"
                    ><span v-if="index">, </span
                    ><a
                        v-if="person.url"
                        :href="person.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="text-brand-soft hover:text-ink underline-offset-4 transition-colors duration-150 hover:underline focus-visible:underline"
                        >{{ person.name }}</a
                    ><template v-else>{{ person.name }}</template></template
                >
            </p>
        </section>
        <PhotosSection
            :posters="issue.posters"
            :backdrops="issue.backdrops"
            :posters-label="trans('media.issue_covers')"
            :backdrops-label="trans('media.photos')"
        />
    </TitlePageLayout>
</template>
