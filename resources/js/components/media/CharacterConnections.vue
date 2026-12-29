<script setup lang="ts">
import Pagination from '@/components/Pagination.vue';
import SearchInput from '@/components/SearchInput.vue';
import SectionHeading from '@/components/SectionHeading.vue';
import { withCount } from '@/lib/format';
import type { ComicCharacter } from '@/types/generated';
import { Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';

const props = defineProps<Pick<ComicCharacter, 'friends' | 'enemies'>>();
const PAGE_SIZE = 12;
const page = ref(1);
const query = ref<string | null>(null);
const tab = ref(0);
const groups = computed(() => {
    const term = query.value?.toLocaleLowerCase();
    return [
        { label: trans('media.character_friends'), people: props.friends },
        { label: trans('media.character_enemies'), people: props.enemies },
    ]
        .filter((group) => group.people.length)
        .map(({ label, people }) => ({
            label,
            matches: term ? people.filter((person) => person.name.toLocaleLowerCase().includes(term)) : people,
        }));
});
const current = computed(() => groups.value[tab.value]);
const visible = computed(() => current.value?.matches.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE) ?? []);
watch([query, tab], () => {
    page.value = 1;
});
</script>

<template>
    <section v-if="current" data-results tabindex="-1">
        <SectionHeading :title="groups.length > 1 ? trans('media.related_characters') : current.label">
            <div class="flex w-full flex-wrap items-center gap-3 sm:w-auto sm:gap-5">
                <div v-if="groups.length > 1" class="flex flex-wrap gap-2">
                    <button
                        v-for="(group, index) in groups"
                        :key="group.label"
                        type="button"
                        class="rounded-lg px-3 py-2 text-base font-semibold transition-colors"
                        :class="tab === index ? 'bg-brand text-on-accent' : 'bg-surface-raised text-ink-muted hover:text-ink'"
                        :aria-pressed="tab === index"
                        @click="tab = index"
                    >
                        {{ withCount(group.label, group.matches.length) }}
                    </button>
                </div>
                <SearchInput
                    v-if="friends.length + enemies.length > PAGE_SIZE"
                    v-model="query"
                    class="w-full sm:w-auto"
                    :delay="100"
                    :placeholder="trans('media.find_character')"
                />
            </div>
        </SectionHeading>
        <ul
            v-if="visible.length"
            class="bg-surface border-line-subtle grid grid-cols-1 gap-x-3 rounded-xl border p-2 sm:gap-x-5 sm:p-3 @min-[20rem]/profile:grid-cols-2 @min-[35rem]/profile:grid-cols-3 @min-[52rem]/profile:grid-cols-4"
        >
            <li v-for="person in visible" :key="person.ref ?? person.name" class="min-w-0">
                <Link
                    v-if="person.ref"
                    :href="route('characters.details', { ref: person.ref })"
                    class="text-ink-secondary hover:bg-surface-raised hover:text-brand-soft flex min-h-12 items-center rounded-lg px-2 py-2 text-base font-medium wrap-anywhere transition-colors sm:px-3"
                >
                    {{ person.name }}
                </Link>
                <span v-else class="text-ink-secondary block px-3 py-2 wrap-anywhere">{{ person.name }}</span>
            </li>
        </ul>
        <p v-else class="text-ink-muted" role="status">{{ trans('common.no_results_for_query', { query: query ?? '' }) }}</p>
        <Pagination
            compact
            :aria-label="current.label"
            class="mt-5"
            :current-page="page"
            :total-pages="Math.ceil(current.matches.length / PAGE_SIZE)"
            @goto="page = $event"
        />
    </section>
</template>
