<script setup lang="ts">
import ComicOverviewText from '@/components/media/ComicOverviewText.vue';
import { useClampOverflow } from '@/composables/useClampOverflow';
import type { ComicCharacter } from '@/types/generated';
import { ChevronDown } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useTemplateRef } from 'vue';

const props = defineProps<Pick<ComicCharacter, 'summary' | 'sections' | 'illustrations'>>();
const article = useTemplateRef('article');
const expanded = ref(false);
const overflows = useClampOverflow(article, () => !expanded.value);
const chapters = computed(() => Object.entries(props.sections));
// Long profiles can have thousands of linked names. Mount later chapters only on demand.
const preview = computed(() => chapters.value.slice(0, 2));
const canExpand = computed(() => overflows.value || chapters.value.length > preview.value.length);

function toggle(): void {
    expanded.value = !expanded.value;
    if (!expanded.value && article.value && article.value.getBoundingClientRect().top < 0) {
        article.value.scrollIntoView({ block: 'start' });
    }
}
</script>

<template>
    <div v-if="summary || chapters.length" class="min-w-0 @min-[42rem]/profile:col-start-2">
        <article
            ref="article"
            class="text-ink-secondary scroll-mt-24 space-y-7 text-base leading-relaxed wrap-anywhere [&_a]:underline [&_a]:underline-offset-2"
            :class="expanded ? 'flow-root' : 'line-clamp-[12] @min-[42rem]/profile:line-clamp-[30]'"
        >
            <p v-if="summary" class="whitespace-pre-line">{{ summary }}</p>
            <section v-for="[name, parts] in expanded ? chapters : preview" :key="name" class="clear-both">
                <h2 class="text-ink mb-3 text-xl font-semibold">{{ name || trans('media.character_biography') }}</h2>
                <img
                    v-if="illustrations[name]"
                    :src="illustrations[name]"
                    alt=""
                    loading="lazy"
                    width="320"
                    height="240"
                    class="float-right mb-3 ml-5 h-auto w-2/5 max-w-60 rounded-lg"
                />
                <div class="whitespace-pre-line"><ComicOverviewText :parts="parts" /></div>
            </section>
        </article>
        <button
            v-if="canExpand"
            type="button"
            class="text-brand-soft mt-2 flex min-h-10 items-center gap-2 font-semibold"
            :aria-expanded="expanded"
            @click="toggle"
        >
            {{ expanded ? trans('media.show_less') : trans('common.show_more') }}
            <ChevronDown class="size-4" :class="{ 'rotate-180': expanded }" />
        </button>
    </div>
</template>
