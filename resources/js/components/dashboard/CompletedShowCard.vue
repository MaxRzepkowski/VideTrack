<script setup lang="ts">
import CompletedCard from '@/components/dashboard/CompletedCard.vue';
import EpisodeProgressBar from '@/components/dashboard/EpisodeProgressBar.vue';
import ProgressCaption from '@/components/media/ProgressCaption.vue';
import ProgressHint from '@/components/media/ProgressHint.vue';
import type { CompletedShow } from '@/composables/useCompletedShows';
import { trans } from 'laravel-vue-i18n';

defineProps<{ entry: CompletedShow }>();
</script>

<template>
    <!-- Ran out of episodes without watching all of them (a season skipped
         along the way): the show is done, "all watched" it is not. -->
    <CompletedCard
        :media="entry.show"
        :rate-label="trans('dashboard.rate_this_series')"
        :subtitle="entry.watchedEpisodes < entry.airedEpisodes ? trans('dashboard.nothing_left_to_watch') : trans('dashboard.all_episodes_watched')"
    >
        <ProgressHint :progress="entry">
            <EpisodeProgressBar :segments="entry.segments" />
            <ProgressCaption
                :text="
                    trans('common.current_of_total_episodes_watched', {
                        current: String(entry.watchedEpisodes),
                        total: String(entry.airedEpisodes),
                    })
                "
                :mobile-text="trans('common.current_of_total', { current: String(entry.watchedEpisodes), total: String(entry.airedEpisodes) })"
            />
        </ProgressHint>
    </CompletedCard>
</template>
