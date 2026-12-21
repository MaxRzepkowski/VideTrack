<script setup lang="ts">
import MetaLine from '@/components/MetaLine.vue';
import { openTooltipOf } from '@/directives/tooltip';
import { hideTooltip } from '@/lib/tooltip';
import { Link } from '@inertiajs/vue3';
import { computed, useTemplateRef } from 'vue';

// The text under a poster: a bold title and one muted line beneath it — a
// year, a role, an episode count, the show an episode belongs to.
//
// The title's link is the card's one link and one keyboard stop: it stretches
// over the whole card, whose frame carries `data-card` (app.css), so a click
// on the poster follows it too. What else in the card answers a click (an
// action bar, a subtitle leading somewhere of its own) stands above it,
// `relative z-10`. The subtitle links only where it leads elsewhere.
//
// A subtitle made of SEVERAL facts comes as a list, not as a sentence the
// caller punctuated: the hairline rule then sets them apart (`MetaLine`).
const props = withDefaults(
    defineProps<{
        title: string;
        subtitle?: string | string[] | null;
        href?: string | null;
        /** Where the second line points, when that is somewhere of its own. */
        subtitleHref?: string | null;
    }>(),
    { subtitle: null, href: null, subtitleHref: null },
);

const ownSubtitleHref = computed(() => (props.subtitleHref === props.href ? null : props.subtitleHref));

// The keyboard is on the link, not on the title's text: a title cut short
// shows whole there too, as it does under the pointer.
const titleText = useTemplateRef<HTMLElement>('titleText');

function showWholeTitle(event: FocusEvent): void {
    if (titleText.value !== null && (event.currentTarget as HTMLElement).matches(':focus-visible')) {
        openTooltipOf(titleText.value);
    }
}
</script>

<template>
    <!-- The block is always two lines tall (70px: 12 + 24 + 2 + 20 + 12), so a
         card with nothing to say on the second line does not stand shorter
         than the cards beside it in the grid — its title centres in the space
         instead of leaving a hole under itself. -->
    <div class="xs:min-h-17.5 xs:p-3 flex min-h-15 flex-col justify-center p-2 text-center">
        <component
            :is="href ? Link : 'div'"
            :href="href ?? undefined"
            :data-card-link="href ? '' : undefined"
            class="text-ink xs:text-base block text-sm font-bold transition-colors duration-150"
            :class="href ? 'hover:text-brand-soft after:absolute after:inset-0' : undefined"
            @focus="showWholeTitle"
            @blur="hideTooltip"
        >
            <!-- The hint on the text, lifted above the link's span over the card
                 so a pointer reaches it; a click on it is still the link's. -->
            <span ref="titleText" v-tooltip.truncated="title" class="relative block truncate">{{ title }}</span>
        </component>
        <component
            :is="ownSubtitleHref ? Link : 'div'"
            v-if="Array.isArray(subtitle) ? subtitle.length : subtitle"
            v-tooltip.truncated="Array.isArray(subtitle) ? null : subtitle"
            :href="ownSubtitleHref ?? undefined"
            class="text-ink-muted mt-0.5 block truncate text-sm font-semibold transition-colors duration-150"
            :class="ownSubtitleHref ? 'hover:text-brand-soft relative z-10' : undefined"
        >
            <MetaLine v-if="Array.isArray(subtitle)" :parts="subtitle" class="justify-center" />
            <template v-else>{{ subtitle }}</template>
        </component>
    </div>
</template>
