<script setup lang="ts">
import EmptyState from '@/components/EmptyState.vue';
import MediaCard from '@/components/media/MediaCard.vue';
import MediaGrid from '@/components/media/MediaGrid.vue';
import PageHeading from '@/components/PageHeading.vue';
import PageMasthead from '@/components/PageMasthead.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatTimestampDate } from '@/lib/format';
import type { MediaSummary } from '@/types/media';
import { Head } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Archive } from '@lucide/vue';

defineProps<{ titles: { media: MediaSummary; goneAt: string | null }[] }>();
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

            <EmptyState v-else :message="trans('media.nothing_in_your_library_is_archived')" />
        </div>
    </AppLayout>
</template>
