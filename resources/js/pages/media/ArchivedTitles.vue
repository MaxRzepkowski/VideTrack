<script setup lang="ts">
import EmptyState from '@/components/EmptyState.vue';
import ArchiveMove from '@/components/media/ArchiveMove.vue';
import MediaCard from '@/components/media/MediaCard.vue';
import MediaGrid from '@/components/media/MediaGrid.vue';
import PageHeading from '@/components/PageHeading.vue';
import PageMasthead from '@/components/PageMasthead.vue';
import SectionHeading from '@/components/SectionHeading.vue';
import { useReloadAfterWrites } from '@/composables/useReloadAfterWrites';
import AppLayout from '@/layouts/AppLayout.vue';
import { leafCode, showTitleOf } from '@/lib/badges';
import { formatTimestampDate } from '@/lib/format';
import { usesIssues } from '@/lib/mediaTypes';
import type { ArchivedTitle, EpisodeChoice } from '@/types/generated';
import { Head } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Archive } from '@lucide/vue';
import { computed } from 'vue';

const props = defineProps<{
    titles: ArchivedTitle[];
    parts: ArchivedTitle[];
    choices: Record<string, EpisodeChoice[]>;
}>();

useReloadAfterWrites(['titles', 'parts', 'choices', 'userStates']);

const sections = computed(() =>
    [
        { title: trans('media.archived_parts'), parts: props.parts.filter((part) => !usesIssues(part.media.type)) },
        { title: trans('media.archived_issues'), parts: props.parts.filter((part) => usesIssues(part.media.type)) },
    ].filter((section) => section.parts.length > 0),
);

function destinations(part: ArchivedTitle): EpisodeChoice[] {
    return part.media.type === 'episode' ? (props.choices[`show:${part.media.extra.removedFromShow}`] ?? []) : [];
}
</script>

<template>
    <AppLayout>
        <Head :title="trans('media.archived_titles')" />

        <PageMasthead>
            <div class="max-w-content mx-auto w-full px-4 pt-8 pb-6 md:px-10">
                <PageHeading :title="trans('media.archived_titles')" :subtitle="trans('media.their_data_source_no_longer_has')">
                    <template #icon><Archive class="size-6" /></template>
                </PageHeading>
            </div>
        </PageMasthead>

        <div class="max-w-content mx-auto w-full flex-1 px-4 pt-2 pb-20 md:px-10">
            <MediaGrid v-if="titles.length">
                <MediaCard
                    v-for="title in titles"
                    :key="`${title.media.type}-${title.media.ref}`"
                    :media="title.media"
                    :subtitle="title.goneAt ? trans('media.gone_since_date', { date: formatTimestampDate(title.goneAt) ?? '' }) : null"
                    show-type-badge
                    with-actions
                />
            </MediaGrid>

            <section v-for="(section, index) in sections" :key="section.title" :class="{ 'mt-10': titles.length || index }">
                <SectionHeading :title="section.title" />
                <MediaGrid>
                    <div v-for="part in section.parts" :key="`${part.media.type}-${part.media.ref}`" class="min-w-0">
                        <MediaCard :media="part.media" :subtitle="showTitleOf(part.media)" :corner-badge="leafCode(part.media)" />
                        <p v-if="part.goneAt" class="text-ink-muted mt-2 text-center text-sm">
                            {{ trans('media.gone_since_date', { date: formatTimestampDate(part.goneAt) ?? '' }) }}
                        </p>
                        <ArchiveMove v-if="destinations(part).length" :part="part" :choices="destinations(part)" />
                    </div>
                </MediaGrid>
            </section>

            <EmptyState v-if="!parts.length && !titles.length" :message="trans('media.nothing_in_your_library_is_archived')" />
        </div>
    </AppLayout>
</template>
