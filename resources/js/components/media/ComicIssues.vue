<script setup lang="ts">
import Pagination from '@/components/Pagination.vue';
import SectionHeading from '@/components/SectionHeading.vue';
import MediaCard from '@/components/media/MediaCard.vue';
import MediaGrid from '@/components/media/MediaGrid.vue';
import { useIssueCovers } from '@/composables/useIssueCovers';
import { leafCode } from '@/lib/badges';
import { formatReleaseDate } from '@/lib/format';
import { mediaUrl } from '@/lib/urls';
import type { IssuePage } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import { router } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { onMounted, ref, useTemplateRef, watch } from 'vue';

const props = defineProps<{ comic: MediaSummary; issues: IssuePage }>();
useIssueCovers(() => props.issues.cards);

const number = ref('');
const section = useTemplateRef('section');

function show(page: number, target = ''): void {
    router.get(
        mediaUrl(props.comic),
        { page, ...(target ? { number: target } : {}) },
        { only: ['issuePage', 'userStates', 'readingEntry', 'fromLibrary', 'removedAtSource'], preserveScroll: true, preserveState: true },
    );
}

function focusIssue(arriving = false): void {
    const selected = props.issues.selected;
    const card = selected ? section.value?.querySelector<HTMLElement>(`[data-issue="${selected}"]`) : null;
    const link = card?.querySelector<HTMLElement>('[data-card-link]');

    if (card && link) {
        // The global page focus leaves an explicit autofocus target in place.
        if (arriving) link.setAttribute('autofocus', '');
        card.scrollIntoView({ block: 'center' });
        link.focus({ preventScroll: true });
    }
}

// Inertia resets the scroll position after mounting a new page. A jump on
// the current page preserves scroll and can move the cursor immediately.
onMounted(() => {
    if (props.issues.selected) requestAnimationFrame(() => focusIssue(true));
});

watch(
    () => props.issues,
    () => {
        if (props.issues.selected) focusIssue();
        else if (!props.issues.missing) section.value?.scrollIntoView({ block: 'start' });
    },
    { flush: 'post' },
);
</script>
<template>
    <section ref="section" data-results tabindex="-1" class="scroll-mt-12 pt-16 outline-none">
        <SectionHeading :title="trans('media.issues')">
            <form v-if="issues.pages > 1" class="flex items-center gap-2" @submit.prevent="show(issues.page, number.trim())">
                <label for="issue-number" class="text-ink-muted text-sm font-semibold">{{ trans('media.jump_to_issue') }}</label>
                <input
                    id="issue-number"
                    v-model="number"
                    required
                    maxlength="100"
                    autocomplete="off"
                    class="border-line bg-surface focus:border-brand h-10 w-24 rounded-lg border px-3 font-semibold outline-none"
                />
                <button
                    type="submit"
                    class="bg-surface-raised text-ink hover:text-brand-soft flex size-10 items-center justify-center rounded-lg"
                    :aria-label="trans('media.jump_to_issue')"
                >
                    <ArrowRight class="size-5" />
                </button>
            </form>
        </SectionHeading>
        <p v-if="issues.missing" role="status" class="text-ink-secondary mb-4">{{ trans('media.issue_not_found') }}</p>
        <MediaGrid>
            <div
                v-for="card in issues.cards"
                :key="card.ref"
                :data-issue="card.ref"
                class="min-w-0 rounded-2xl"
                :class="issues.selected === card.ref ? 'ring-brand ring-offset-surface-base ring-2 ring-offset-2' : ''"
            >
                <MediaCard
                    :media="card"
                    :corner-badge="leafCode(card)"
                    :subtitle="formatReleaseDate(typeof card.extra.coverDate === 'string' ? card.extra.coverDate : null, 'month')"
                    :show-type-badge="false"
                />
            </div>
        </MediaGrid>
        <Pagination class="mt-8" :current-page="issues.page" :total-pages="issues.pages" @goto="(page) => show(page)" />
    </section>
</template>
