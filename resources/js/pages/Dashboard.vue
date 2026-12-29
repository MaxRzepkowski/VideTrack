<script setup lang="ts">
import { CALENDAR, groupOf } from '@/lib/navigation';
import CalendarSection from '@/components/dashboard/CalendarSection.vue';
import CompletedPlayingCard from '@/components/dashboard/CompletedPlayingCard.vue';
import CompletedShowCard from '@/components/dashboard/CompletedShowCard.vue';
import PlayingCard from '@/components/dashboard/PlayingCard.vue';
import StatTile from '@/components/dashboard/StatTile.vue';
import UpNextCard from '@/components/dashboard/UpNextCard.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorBanner from '@/components/ErrorBanner.vue';
import MediaGrid from '@/components/media/MediaGrid.vue';
import PageSection from '@/components/PageSection.vue';
import ScrollRow from '@/components/ScrollRow.vue';
import SectionHeading from '@/components/SectionHeading.vue';
import SectionMoreLink from '@/components/SectionMoreLink.vue';
import ShowMoreToggle from '@/components/ShowMoreToggle.vue';
import { Button } from '@/components/ui/button';
import { useCompletedShows } from '@/composables/useCompletedShows';
import { useFinishedPlaying } from '@/composables/useFinishedPlaying';
import { useReadingShelf } from '@/composables/useIssueCovers';
import { usePreferences } from '@/composables/usePreferences';
import { useReloadAfterWrites } from '@/composables/useReloadAfterWrites';
import { useShelfLimit } from '@/composables/useShelfLimit';
import AppLayout from '@/layouts/AppLayout.vue';
import { countLabel } from '@/lib/counts';
import { inRegistryOrder } from '@/lib/mediaTypes';
import { signedInUser } from '@/lib/pageContext';
import { isPositionCounter } from '@/lib/progress';
import type { CalendarDay, PlayingEntry, UpNextEntry, WatchStats } from '@/types/media';
import { Head, Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { BookOpenText, CalendarDays, ChartNoAxesColumnIncreasing, Gamepad2, ListVideo, Search } from '@lucide/vue';
import { computed, ref } from 'vue';

const props = defineProps<{
    stats: Record<string, WatchStats>;
    upNext: UpNextEntry[];
    playing: PlayingEntry[];
    calendar: CalendarDay[];
    /** How many days the calendar shows at most: fewer still keep their width. */
    calendarSlots: number;
    /** How much of the instance needs its admin: zero for everyone else. */
    attention: number;
}>();

// Up Next, now playing, the calendar and the stats all move with a write.
useReloadAfterWrites(['stats', 'upNext', 'playing', 'calendar', 'userStates']);

const user = signedInUser();
const preferences = usePreferences();

// A show finished on this page swaps its entry for a completion card until
// the user rates it or leaves, so the section does not empty a slot out from
// under the cursor.
const completed = useCompletedShows(
    () => props.upNext,
    () => preferences.value.up_next_keep_finished,
);

// Both card kinds share the grid; the freshly finished ones lead, matching
// the section's sort by the most recent play.
const upNextRows = computed(() => [
    ...completed.value.map((show) => ({ key: `completed-${show.show.type}-${show.show.ref}`, completed: show, entry: null })),
    ...props.upNext.map((entry) => ({ key: `${entry.show.type}-${entry.show.ref}`, completed: null, entry })),
]);

// Up Next stays scannable: ~10 cards by default, rounded up to a whole row,
// the rest behind a toggle.
const UP_NEXT_LIMIT = useShelfLimit(10);
const upNextExpanded = ref(false);
const visibleUpNext = computed(() => (upNextExpanded.value ? upNextRows.value : upNextRows.value.slice(0, UP_NEXT_LIMIT.value)));
const hiddenUpNextCount = computed(() => upNextRows.value.length - UP_NEXT_LIMIT.value);

// Games and reading types are all "in progress" flat types, but they are
// different activities — playing and reading each get their own section
// (books, manga and comics share the reading shelf).
// A title finished there stays as a completion card, like a finished show in
// Up Next, and leads its shelf the same way.
const playing = useReadingShelf(() => props.playing);
const finishedPlaying = useFinishedPlaying(
    () => playing.value,
    () => preferences.value.up_next_keep_finished,
);

const shelfRows = (reading: boolean) => [
    ...finishedPlaying.value
        .filter((finished) => isPositionCounter(finished.media) === reading)
        .map((finished) => ({ key: `finished-${finished.media.type}-${finished.media.ref}`, finished, entry: null })),
    ...playing.value
        .filter((entry) => isPositionCounter(entry.media) === reading)
        .map((entry) => ({ key: `${entry.media.type}-${entry.media.ref}`, finished: null, entry })),
];

const playingRows = computed(() => shelfRows(false));
const readingRows = computed(() => shelfRows(true));

// Every configured root type has a zeroed bucket from the backend, so a new
// account sees the same set of tiles as an active one.
const statKinds = computed(() => inRegistryOrder(Object.keys(props.stats)));
</script>

<template>
    <AppLayout>
        <Head :title="trans('common.dashboard')" />
        <!-- A page read by its headings starts with its name; the eye has the header for it. -->
        <h1 class="sr-only">{{ trans('common.dashboard') }}</h1>

        <!-- The page is a list of full-width bands; each one holds its own
             container, so a band's background reaches both screen edges. -->
        <div class="flex w-full flex-1 flex-col">
            <!-- The admin's one word about the instance: what it says is on the Instance page. -->
            <div v-if="attention > 0" class="max-w-content mx-auto w-full px-4 pt-6 md:px-10">
                <ErrorBanner
                    :message="countLabel('dashboard.count_issues_need_your_attention', attention)"
                    :link="{ href: route('settings.instance.index'), label: trans('dashboard.see_what_needs_attention') }"
                />
            </div>
            <PageSection>
                <!-- The stat band names itself like every other section, at the
                     same scale — the page has no separate page-level title. -->
                <SectionHeading
                    :title="trans('dashboard.your_stats')"
                    :subtitle="trans('dashboard.your_viewing_gaming_and_reading_activity')"
                    compact-on-mobile
                >
                    <template #icon><ChartNoAxesColumnIncreasing class="xs:size-6 size-5" /></template>
                    <SectionMoreLink :href="route('statistics')" :label="trans('statistics.title')" placement="heading" />
                </SectionHeading>

                <!-- Optional tiles follow configured modules, including for a
                     fresh account whose counters are all still zero, in the
                     registry's order. -->
                <ScrollRow>
                    <!-- Three to a view from `lg`, two from `sm`, one on a
                         phone: each basis is the row split that many ways,
                         less the gaps in between. The phone keeps 3.5rem
                         back so a sliver of the next tile always shows —
                         there are no arrows down there to say the row goes
                         on. `grow` covers the accounts that track fewer
                         types than the view holds: those fill the width
                         instead of leaving a hole. -->
                    <StatTile
                        v-for="kind in statKinds"
                        :key="kind"
                        :kind="kind"
                        :stats="stats[kind]"
                        class="shrink-0 grow basis-[calc(100%-3.5rem)] snap-start sm:basis-[calc((100%-1rem)/2)] lg:basis-[calc((100%-2rem)/3)]"
                    />
                </ScrollRow>
                <SectionMoreLink :href="route('statistics')" :label="trans('statistics.title')" placement="below" />
            </PageSection>

            <PageSection tone="subtle">
                <SectionHeading :title="trans('dashboard.up_next_to_watch')" :subtitle="trans('dashboard.continue_watching_the_shows_you_have')">
                    <template #icon><ListVideo class="size-6" /></template>
                    <SectionMoreLink :href="route('users.progress', { user: user.username })" :label="trans('common.progress')" placement="heading" />
                </SectionHeading>

                <EmptyState v-if="upNextRows.length === 0" :message="trans('dashboard.nothing_here_yet_mark_an_episode')">
                    <!-- A step smaller on a phone, and free to break where a language needs more room than a narrow one has. -->
                    <Button class="h-auto min-h-11 text-sm whitespace-normal sm:text-base" as-child>
                        <Link :href="route('search')">
                            <Search />
                            {{ trans('common.search_movies_and_tv_shows') }}
                        </Link>
                    </Button>
                </EmptyState>
                <template v-else>
                    <MediaGrid>
                        <template v-for="row in visibleUpNext" :key="row.key">
                            <CompletedShowCard v-if="row.completed" :entry="row.completed" />
                            <UpNextCard v-else-if="row.entry" :entry="row.entry" />
                        </template>
                    </MediaGrid>
                    <ShowMoreToggle v-if="hiddenUpNextCount > 0" v-model="upNextExpanded" :hidden-count="hiddenUpNextCount" />
                </template>
                <SectionMoreLink :href="route('users.progress', { user: user.username })" :label="trans('common.progress')" placement="below" />
            </PageSection>

            <!-- Games and books live in their own sections — they are not
                 "up next", they are being played / read right now. Every band
                 that holds media shares one tone; the calendar below is not a
                 shelf of titles and keeps the page background. -->
            <PageSection v-if="playingRows.length > 0" tone="subtle">
                <SectionHeading :title="trans('dashboard.currently_playing')" :subtitle="trans('dashboard.your_games_in_progress')">
                    <template #icon><Gamepad2 class="size-6" /></template>
                    <SectionMoreLink :href="route('users.progress', { user: user.username })" :label="trans('common.progress')" placement="heading" />
                </SectionHeading>
                <MediaGrid>
                    <template v-for="row in playingRows" :key="row.key">
                        <CompletedPlayingCard v-if="row.finished" :entry="row.finished" />
                        <PlayingCard v-else-if="row.entry" :entry="row.entry" />
                    </template>
                </MediaGrid>
                <SectionMoreLink :href="route('users.progress', { user: user.username })" :label="trans('common.progress')" placement="below" />
            </PageSection>

            <PageSection v-if="readingRows.length > 0" tone="subtle">
                <SectionHeading :title="trans('dashboard.currently_reading')" :subtitle="trans('dashboard.your_books_manga_and_comics_in')">
                    <template #icon><BookOpenText class="size-6" /></template>
                    <SectionMoreLink :href="route('users.progress', { user: user.username })" :label="trans('common.progress')" placement="heading" />
                </SectionHeading>
                <MediaGrid>
                    <template v-for="row in readingRows" :key="row.key">
                        <CompletedPlayingCard v-if="row.finished" :entry="row.finished" />
                        <PlayingCard v-else-if="row.entry" :entry="row.entry" />
                    </template>
                </MediaGrid>
                <SectionMoreLink :href="route('users.progress', { user: user.username })" :label="trans('common.progress')" placement="below" />
            </PageSection>

            <PageSection>
                <SectionHeading
                    :group="groupOf(CALENDAR)"
                    :title="trans('common.calendar')"
                    :subtitle="trans('common.upcoming_releases_from_the_titles_you')"
                >
                    <template #icon><CalendarDays class="size-6" /></template>
                    <SectionMoreLink :href="route('calendar')" :label="trans('common.calendar')" placement="heading" />
                </SectionHeading>
                <CalendarSection :days="calendar" :slots="calendarSlots" />
                <SectionMoreLink :href="route('calendar')" :label="trans('common.calendar')" placement="below" />
            </PageSection>
        </div>
    </AppLayout>
</template>
