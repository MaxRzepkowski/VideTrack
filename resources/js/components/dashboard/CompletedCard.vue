<script setup lang="ts">
import CardBusyOverlay from '@/components/media/CardBusyOverlay.vue';
import CardCaption from '@/components/media/CardCaption.vue';
import MediaStateMarkers from '@/components/media/MediaStateMarkers.vue';
import UserRatingBadge from '@/components/media/UserRatingBadge.vue';
import { useMediaActions } from '@/composables/useMediaActions';
import { useMediaModals } from '@/composables/useMediaModals';
import { mediaImage, mediaImageSrcSet } from '@/lib/images';
import { POSTER_CARD_SIZES } from '@/lib/ui';
import { mediaUrl } from '@/lib/urls';
import type { MediaSummary } from '@/types/media';
import { trans } from 'laravel-vue-i18n';
import { Star } from '@lucide/vue';
import { computed } from 'vue';

// A title finished on this visit, left on its shelf for the one thing still
// to do with it: rating it. The strip under the card is the shelf's own.
const props = defineProps<{ media: MediaSummary; subtitle: string }>();

const { openRate } = useMediaModals();
const { stateOf } = useMediaActions();

const state = stateOf(() => props.media);

const poster = computed(() => mediaImage(props.media.posterPath, 'w500'));
const href = computed(() => mediaUrl(props.media));
</script>

<template>
    <div data-tooltip-group class="group flex h-full flex-col">
        <!-- Permanently in the colour the other cards only reach on hover:
             the one card in the grid that is not a shelf entry. -->
        <div data-card class="border-brand bg-surface xs:rounded-2xl flex flex-col overflow-hidden rounded-xl border">
            <div class="bg-surface-raised aspect-poster relative w-full overflow-hidden">
                <img
                    v-if="poster"
                    :src="poster"
                    :srcset="mediaImageSrcSet(media.posterPath, [185, 342, 500])"
                    :sizes="POSTER_CARD_SIZES"
                    alt=""
                    width="500"
                    height="750"
                    loading="lazy"
                    class="h-full w-full object-cover"
                />
                <div v-else aria-hidden="true" class="from-surface-raised to-line h-full w-full bg-gradient-to-br"></div>
                <!-- Where an Up Next card points at its next episode: there is
                     nothing left to point at, the title is done. -->
                <div
                    class="text-ink shadow-card xs:top-3 xs:left-3 xs:px-2.5 xs:py-1 bg-scrim/80 absolute top-2 left-2 rounded-md px-1.5 py-0.5 text-sm font-extrabold backdrop-blur-sm"
                >
                    {{ trans('common.completed') }}
                </div>
                <MediaStateMarkers :media="media" />
                <!-- The rating lands where it lands on every other card:
                     the ring fills, which is what confirms the click
                     before the card retires. -->
                <UserRatingBadge
                    v-if="state.rating !== null"
                    :rating="state.rating"
                    class="xs:right-3! xs:bottom-3! xs:scale-100 right-2! bottom-2! origin-bottom-right scale-80"
                />
                <CardBusyOverlay :media="media" />
            </div>
            <!-- The action bar of a finished title is a single action: the one
                 thing left to do with it. -->
            <div class="border-surface-overlay bg-surface-raised relative z-10 flex items-stretch border-y">
                <button
                    type="button"
                    :aria-label="trans('common.action_on_title', { action: trans('media.rate_this_title'), title: media.title })"
                    class="text-ink hover:bg-highlight/5 flex min-w-0 flex-1 items-center justify-center gap-2 px-3 py-2.5 text-base font-bold transition-colors duration-150"
                    @click="openRate(media)"
                >
                    <Star class="fill-action-rating text-action-rating size-6 shrink-0" :stroke-width="1" />
                    <span class="truncate">{{ trans('media.rate_this_title') }}</span>
                </button>
            </div>
            <CardCaption :title="media.title" :subtitle="subtitle" :href="href" />
        </div>
        <div class="mt-auto pt-5">
            <slot />
        </div>
    </div>
</template>
