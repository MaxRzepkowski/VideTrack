<script setup lang="ts">
import MetaLine from '@/components/MetaLine.vue';
import SectionHeading from '@/components/SectionHeading.vue';
import ShowMoreToggle from '@/components/ShowMoreToggle.vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';

const props = defineProps<{ groups: Record<string, string[]> }>();

const PREVIEW_ROWS = 4;
const expanded = ref(false);
const hiddenCount = computed(() => Object.values(props.groups).reduce((count, names) => count + Math.max(0, names.length - PREVIEW_ROWS), 0));

// Keep the full credit when a range repeats the # sign or includes editorial notes.
function creditParts(line: string): string[] {
    const start = line.search(/\s+#\d/);
    return start < 0 ? [line] : [line.slice(0, start), line.slice(start).trimStart()];
}
</script>

<template>
    <section>
        <SectionHeading :title="trans('media.creators')" />
        <div class="grid gap-6 sm:grid-cols-2" :class="{ 'xl:grid-cols-3': Object.keys(groups).length === 3 }">
            <div v-for="(names, role) in groups" :key="role" class="min-w-0">
                <h3 class="text-ink mb-3 font-semibold">{{ role }}</h3>
                <ul class="text-ink-muted space-y-2 text-sm leading-relaxed">
                    <li
                        v-for="(line, index) in expanded ? names : names.slice(0, PREVIEW_ROWS)"
                        :key="index"
                        :class="{ 'line-clamp-2': !expanded && hiddenCount > 0 }"
                    >
                        <MetaLine :parts="creditParts(line)" wrap :lead="1" />
                    </li>
                </ul>
            </div>
        </div>
        <ShowMoreToggle v-if="hiddenCount" v-model="expanded" :hidden-count="hiddenCount" />
    </section>
</template>
