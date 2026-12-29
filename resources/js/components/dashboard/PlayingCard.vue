<script setup lang="ts">
import CounterProgress from '@/components/dashboard/CounterProgress.vue';
import CardBusyOverlay from '@/components/media/CardBusyOverlay.vue';
import CardCaption from '@/components/media/CardCaption.vue';
import MediaActionBar from '@/components/media/MediaActionBar.vue';
import MediaStateMarkers from '@/components/media/MediaStateMarkers.vue';
import UserRatingBadge from '@/components/media/UserRatingBadge.vue';
import { useMediaActions } from '@/composables/useMediaActions';
import { mediaImage, mediaImageSrcSet } from '@/lib/images';
import { activityProgress } from '@/lib/progress';
import MediaCard from '@/components/media/MediaCard.vue';
import { useShelfEntry } from '@/composables/useShelfEntry';
import { usePreferences } from '@/composables/usePreferences';
import { leafCode } from '@/lib/badges';
import { POSTER_CARD_SIZES } from '@/lib/ui';
import { mediaUrl } from '@/lib/urls';
import { usesIssues } from '@/lib/mediaTypes';
import type { PlayingEntry } from '@/types/media';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';

// The store carries both flat counters and the comic's current reading cycle.
const props = defineProps<{ entry: PlayingEntry }>();

const { stateOf } = useMediaActions();
const preferences = usePreferences();

const entry = useShelfEntry(
    () => props.entry,
    (row) => row.nextPart ?? row.media,
);
const state = stateOf(() => entry.value.media);

const poster = computed(() => mediaImage(entry.value.media.posterPath, 'w500'));
const href = computed(() => mediaUrl(entry.value.media));

const next = computed(() => {
    const { media, nextPart } = entry.value;
    if (!nextPart) return null;

    const posterPath =
        preferences.value.reading_cover === 'series' ? (media.posterPath ?? nextPart.posterPath) : (nextPart.posterPath ?? media.posterPath);

    return { ...nextPart, posterPath };
});
const progress = computed(() => activityProgress({ media: entry.value.media, ...state.value }));
</script>

<template>
    <MediaCard
        v-if="next"
        :media="next"
        :corner-badge="leafCode(next)"
        :subtitle="entry.media.title"
        :subtitle-href="href"
        :show-type-badge="false"
    />
    <!-- An old counter may still be waiting for its first complete issue list. -->
    <MediaCard v-else-if="usesIssues(entry.media.type)" :media="entry.media" />
    <div v-else data-tooltip-group class="flex h-full flex-col">
        <!-- The hover colour belongs to the card itself, not to the progress
             below it: reading how far you are is not aiming at the poster. -->
        <div
            data-card
            class="border-line-subtle bg-surface hover:border-brand xs:rounded-2xl flex flex-col overflow-hidden rounded-xl border transition-colors duration-150"
        >
            <div class="bg-surface-raised aspect-poster relative w-full overflow-hidden">
                <img
                    v-if="poster"
                    :src="poster"
                    :srcset="mediaImageSrcSet(entry.media.posterPath, [185, 342, 500])"
                    :sizes="POSTER_CARD_SIZES"
                    alt=""
                    width="500"
                    height="750"
                    loading="lazy"
                    class="h-full w-full object-cover"
                />
                <div v-else aria-hidden="true" class="from-surface-raised to-line h-full w-full bg-gradient-to-br"></div>
                <div class="scrim-bottom absolute inset-0"></div>
                <MediaStateMarkers :media="entry.media" />
                <UserRatingBadge
                    v-if="state.rating !== null"
                    :rating="state.rating"
                    class="xs:right-3! xs:bottom-3! xs:scale-100 right-2! bottom-2! origin-bottom-right scale-80"
                />
                <CardBusyOverlay :media="entry.media" />
            </div>
            <MediaActionBar class="relative z-10" :media="entry.media" />
            <CardCaption :title="entry.media.title" :subtitle="String(entry.media.year ?? trans('common.n_a'))" :href="href" />
        </div>
        <div v-if="progress" class="mt-auto pt-5">
            <CounterProgress :view="progress" />
        </div>
    </div>
</template>
