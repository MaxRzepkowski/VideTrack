<script setup lang="ts">
import { viewingDate } from '@/lib/viewingDate';
import { countLabel } from '@/lib/counts';
import { formatNumber } from '@/lib/format';
import { shownStatusLabel, shownStatusVisual, type ShownStatus } from '@/lib/status';
import type { ActivityEntry } from '@/types/media';
import { trans } from 'laravel-vue-i18n';
import { Star, Trash2 } from '@lucide/vue';
import { computed } from 'vue';

/**
 * The line under a card of a log panel: the date, or — while a rating orders
 * a visitor's page — the owner's rating, right under the poster that carries
 * the visitor's own, so the two read one over the other.
 */
const props = defineProps<{
    entry: ActivityEntry;
    ownerName: string;
    isOwner: boolean;
    /** The server's call: the owner's rating stands here instead of the date. */
    ownerRatingShown: boolean;
    /** Owner-only removal; null when the panel has nothing to remove. */
    removeLabel: string | null;
}>();

const emit = defineEmits<{ remove: [] }>();

const timesFinished = computed(() => (props.entry.completions === null ? null : countLabel('users.times_finished', props.entry.completions)));

// How the attempt closed, in the status card's glyphs so a history mixing
// finishes and drops reads at a glance. Neutral, not the status colours: the
// card's action bar above shows the title as it stands now in those, and the
// two must not read as one.
const outcome = computed(() => {
    if (props.entry.outcome === null) {
        return null;
    }

    const status: ShownStatus = props.entry.outcome === 'completed' ? 'watched' : 'dropped';

    return { icon: shownStatusVisual(status).icon, label: shownStatusLabel(status) };
});

const ownerRating = computed(() =>
    props.entry.rating === null
        ? trans('users.owner_unrated', { name: props.ownerName })
        : trans('users.owner_rated', { name: props.ownerName, rating: String(props.entry.rating) }),
);
</script>

<template>
    <p v-if="entry.media.extra.removedFromShow" class="text-ink-secondary mt-2 text-center text-sm font-semibold">
        {{ trans('media.removed_at_source') }}
    </p>
    <div class="text-ink-faint mt-2 flex items-center justify-center gap-2 text-sm font-semibold">
        <span v-if="ownerRatingShown" v-tooltip="ownerRating" class="text-ink-secondary flex items-center gap-1">
            <Star v-if="entry.rating !== null" class="text-action-rating size-3.5 fill-current" aria-hidden="true" />
            <span aria-hidden="true">{{ entry.rating ?? '–' }}</span>
            <span class="sr-only">{{ ownerRating }}</span>
        </span>
        <template v-else>
            <template v-if="entry.completions !== null">
                <span v-tooltip="timesFinished">
                    <span aria-hidden="true">{{ trans('users.times_finished_short', { count: formatNumber(entry.completions) }) }}</span>
                    <span class="sr-only">{{ timesFinished }}</span>
                </span>
                <span class="bg-line h-2 w-px shrink-0" aria-hidden="true"></span>
            </template>
            <span v-if="outcome" v-tooltip="outcome.label" class="flex items-center">
                <component :is="outcome.icon" class="text-ink-secondary size-4" aria-hidden="true" />
                <span class="sr-only">{{ outcome.label }}</span>
            </span>
            <span>{{ viewingDate(entry.at) }}</span>
        </template>
        <!-- The page asks before the entry goes. -->
        <button
            v-if="isOwner && removeLabel !== null && entry.id !== null"
            v-tooltip="removeLabel"
            :aria-label="trans('common.action_on_title', { action: removeLabel, title: entry.media.title })"
            type="button"
            class="text-ink-faint hover:text-danger flex items-center gap-1 rounded-md px-1.5 py-0.5 transition-colors duration-150"
            @click="emit('remove')"
        >
            <Trash2 class="size-3.5" />
        </button>
    </div>
</template>
