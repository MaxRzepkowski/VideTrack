<script setup lang="ts">
import HeadingSmall from '@/components/HeadingSmall.vue';
import SettingsCard from '@/components/settings/SettingsCard.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { splitAtPlaceholder } from '@/lib/format';
import { jsonFetch } from '@/lib/http';
import { viewerIsAdmin } from '@/lib/pageContext';
import { adminVersionLine, memberVersionLine, versionLook } from '@/lib/updates';
import type { SharedData } from '@/types';
import type { DataSourceCredit, VersionStatus } from '@/types/generated';
import { Head, usePage } from '@inertiajs/vue3';
import { ArrowUpRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref } from 'vue';

// The sources come credited by the modules that use them, their notices
// already in the reader's language. The source comes shared with every page,
// for the footer.
const props = defineProps<{
    dataSources: DataSourceCredit[];
    /** What the instance last learnt of its releases; unchecked when it knows nothing fresh. */
    versionStatus: VersionStatus;
}>();

const { sourceUrl } = usePage<SharedData>().props;

const status = ref<VersionStatus>(props.versionStatus);
const line = computed(() => (viewerIsAdmin() ? adminVersionLine(status.value) : memberVersionLine(status.value)));

const look = computed(() => versionLook(status.value.state));

// The page renders what is remembered and asks for the rest itself, so opening
// it never waits on GitHub. A request that fails reads as a failed check.
onMounted(async () => {
    if (status.value.state !== 'unchecked') {
        return;
    }

    try {
        const response = await jsonFetch(route('settings.about.check-for-updates'), { method: 'POST' });
        status.value = response.ok ? ((await response.json()) as { data: VersionStatus }).data : { ...status.value, state: 'unanswered' };
    } catch {
        status.value = { ...status.value, state: 'unanswered' };
    }
});

// @view A licence a notice links to: the app's own, or a credit's two fields put together.
type License = { name: string; url: string };

const AGPL: License = { name: 'GNU AGPL-3.0', url: 'https://www.gnu.org/licenses/agpl-3.0' };

/**
 * Translations stay plain text — no HTML in the JSON files. A sentence names
 * its licence with `:license`, and only that name carries the link.
 */
function noticeParts(notice: string, license?: License): Array<{ text: string; url?: string }> {
    const { before, after } = splitAtPlaceholder(notice, ':license');

    if (after === null || !license) {
        return [{ text: notice }];
    }

    return [{ text: before }, { text: license.name, url: license.url }, { text: after }];
}

function licenseOf(credit: DataSourceCredit): License | undefined {
    return credit.licenseName !== null && credit.licenseUrl !== null ? { name: credit.licenseName, url: credit.licenseUrl } : undefined;
}

const LINK_CLASS = 'hover:text-ink underline underline-offset-4';
</script>

<template>
    <AppLayout>
        <Head :title="trans('common.about')" />

        <SettingsLayout>
            <div class="space-y-8">
                <HeadingSmall :title="trans('common.about')" :description="trans('app.track_movies_tv_shows_games_books')" />

                <SettingsCard>
                    <SettingsRow :title="trans('app.version_version', { version: status.version })" layout="inline">
                        <template #description>
                            <template v-if="line">
                                <p :class="['mt-0.5 flex items-center gap-2 text-sm', look.tone, look.icon && 'font-medium']" aria-live="polite">
                                    <component
                                        :is="look.icon"
                                        v-if="look.icon"
                                        :class="['size-4 shrink-0', look.spin && 'animate-spin']"
                                        aria-hidden="true"
                                    />
                                    {{ line.text }}
                                </p>
                                <p v-if="line.detail" :class="['text-ink-muted mt-0.5 text-sm', look.icon && 'pl-6']">{{ line.detail }}</p>
                            </template>
                        </template>
                        <Button v-if="line?.url" size="sm" as-child>
                            <a :href="line.url" target="_blank" rel="noopener">
                                {{ trans('common.whats_new') }}
                                <ArrowUpRight class="size-4" aria-hidden="true" />
                            </a>
                        </Button>
                    </SettingsRow>
                    <SettingsRow :title="trans('settings.license')" layout="inline">
                        <template #description>
                            <p class="text-ink-muted mt-0.5 text-sm">
                                <template v-for="(part, index) in noticeParts(trans('app.videtrack_is_free_software_under_the'), AGPL)" :key="index">
                                    <a v-if="part.url" :href="part.url" target="_blank" rel="noopener" :class="LINK_CLASS">{{ part.text }}</a>
                                    <template v-else>{{ part.text }}</template>
                                </template>
                            </p>
                            <p class="text-ink-muted mt-0.5 text-sm">{{ trans('app.built_with_laravel_vue_and_other') }}</p>
                        </template>
                    </SettingsRow>
                    <SettingsRow :title="trans('app.source_code')" layout="inline">
                        <template #description>
                            <p class="text-ink-muted mt-0.5 text-sm break-all">
                                <a :href="sourceUrl" target="_blank" rel="noopener" :class="LINK_CLASS">{{ sourceUrl }}</a>
                            </p>
                        </template>
                    </SettingsRow>
                </SettingsCard>

                <SettingsCard :title="trans('app.data_sources')">
                    <div v-for="entry in dataSources" :key="entry.name" class="py-5 first:pt-0 last:pb-0">
                        <a
                            :href="entry.url"
                            target="_blank"
                            rel="noopener"
                            class="text-ink hover:text-brand-soft inline-block text-base font-semibold"
                        >
                            <img
                                v-if="entry.logo"
                                :src="entry.logo"
                                :alt="entry.name"
                                :width="entry.logoWidth ?? undefined"
                                :height="entry.logoHeight ?? undefined"
                                loading="lazy"
                                class="h-4 w-auto"
                            />
                            <template v-else>{{ entry.name }}</template>
                        </a>
                        <p v-for="(notice, index) in entry.notices" :key="index" class="text-ink-muted mt-2 text-sm">
                            <template v-for="(part, partIndex) in noticeParts(notice, licenseOf(entry))" :key="partIndex">
                                <a v-if="part.url" :href="part.url" target="_blank" rel="noopener" :class="LINK_CLASS">{{ part.text }}</a>
                                <template v-else>{{ part.text }}</template>
                            </template>
                        </p>
                    </div>
                </SettingsCard>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
