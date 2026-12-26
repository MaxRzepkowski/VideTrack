<script setup lang="ts">
import BackTrail from '@/components/BackTrail.vue';
import MediaCard from '@/components/media/MediaCard.vue';
import MediaGrid from '@/components/media/MediaGrid.vue';
import PageHeading from '@/components/PageHeading.vue';
import PageMasthead from '@/components/PageMasthead.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { leafCode, showTitleOf } from '@/lib/badges';
import { countLabel } from '@/lib/counts';
import { formatTimestampDate } from '@/lib/format';
import type { MediaSummary } from '@/types/media';
import type { NotificationEntry } from '@/types/notifications';
import { Head, Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { Bell } from '@lucide/vue';
import { computed } from 'vue';

const props = defineProps<{
    notification: NotificationEntry;
    items: { media: MediaSummary | null; available: boolean }[];
}>();

const title = props.notification.title;

// A title nobody keeps any more has been deleted since; there is no card to
// lead to, so it is only counted.
const available = computed(() => props.items.flatMap((item) => (item.media === null ? [] : [item.media])));
const deleted = computed(() => props.items.length - available.value.length);
</script>

<template>
    <AppLayout>
        <Head :title="title" />

        <PageMasthead>
            <div class="max-w-content mx-auto w-full px-4 pt-8 pb-6 md:px-10">
                <BackTrail :levels="[{ label: trans('common.notifications'), href: route('notifications.index') }]" />
                <PageHeading :title="title" :subtitle="formatTimestampDate(notification.createdAt)">
                    <template #icon><Bell class="size-6" /></template>
                </PageHeading>
            </div>
        </PageMasthead>

        <div class="max-w-content mx-auto w-full flex-1 px-4 pt-2 pb-20 md:px-10">
            <MediaGrid v-if="available.length">
                <MediaCard
                    v-for="media in available"
                    :key="`${media.type}-${media.ref}`"
                    :media="media"
                    :subtitle="showTitleOf(media)"
                    :corner-badge="leafCode(media)"
                    show-type-badge
                    with-actions
                />
            </MediaGrid>

            <p v-if="deleted > 0" class="text-ink-muted mt-6 text-sm">
                {{ countLabel('notifications.count_of_them_has_been_deleted', deleted) }}
            </p>

            <p v-if="notification.event === 'titles_removed'" class="mt-6 text-sm">
                <Link :href="route('library.archived')" class="text-brand-soft hover:text-ink font-semibold transition-colors duration-150">
                    {{ trans('notifications.all_archived_titles_in_your_library') }}
                </Link>
            </p>

            <p v-if="notification.event === 'collection_removed'" class="text-ink-muted mt-6 text-sm">
                {{ trans('notifications.its_titles_stay_you_no_longer_follow') }}
            </p>
        </div>
    </AppLayout>
</template>
