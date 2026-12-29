<script setup lang="ts">
import SectionHeading from '@/components/SectionHeading.vue';
import PortraitStrip from '@/components/media/PortraitStrip.vue';
import { withCount } from '@/lib/format';
import { pageLocale } from '@/lib/pageContext';
import type { CharacterPortrait, IssueCredit } from '@/types/generated';
import { Link } from '@inertiajs/vue3';
import { User } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';

const props = defineProps<{ characters: IssueCredit[]; portraits?: Record<string, CharacterPortrait> }>();
const broken = ref(new Set<string>());
const entries = computed(() =>
    props.characters
        .map(({ ref, name, url }) => {
            const portrait = ref ? props.portraits?.[ref] : undefined;
            return {
                name,
                portrait: portrait?.url,
                appearances: portrait?.appearances ?? -1,
                tag: ref ? Link : url ? 'a' : 'span',
                attrs: ref ? { href: route('characters.details', { ref }) } : url ? { href: url, target: '_blank', rel: 'noopener noreferrer' } : {},
            };
        })
        .sort((a, b) => b.appearances - a.appearances || a.name.localeCompare(b.name, pageLocale())),
);
const illustrated = computed(() => entries.value.some(({ portrait }) => portrait && !broken.value.has(portrait)));
</script>

<template>
    <section>
        <SectionHeading :title="withCount(trans('media.job_characters'), characters.length)" />
        <component :is="illustrated ? PortraitStrip : 'div'" :class="{ 'grid gap-x-6 sm:grid-cols-2 lg:grid-cols-3': !illustrated }">
            <component
                :is="entry.tag"
                v-for="(entry, index) in entries"
                :key="index"
                v-bind="entry.attrs"
                class="group text-ink block min-w-0 text-base font-semibold wrap-anywhere"
                :class="[
                    illustrated ? 'snap-start' : 'border-line-subtle border-b py-3',
                    entry.attrs.href && 'hover:text-brand-soft focus-visible:text-brand-soft',
                ]"
            >
                <span
                    v-if="illustrated"
                    class="border-line-subtle bg-surface-raised group-hover:border-brand aspect-poster mb-2 flex w-full items-center justify-center overflow-hidden rounded-xl border transition-colors duration-150"
                >
                    <img
                        v-if="entry.portrait && !broken.has(entry.portrait)"
                        :src="entry.portrait"
                        alt=""
                        width="185"
                        height="278"
                        loading="lazy"
                        class="h-full w-full object-cover object-top"
                        @error="broken.add(entry.portrait)"
                    />
                    <User v-else class="text-ink-muted size-8" aria-hidden="true" />
                </span>
                {{ entry.name }}
            </component>
        </component>
    </section>
</template>
