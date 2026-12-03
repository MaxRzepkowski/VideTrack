<script setup lang="ts">
import Hairline from '@/components/Hairline.vue';
import InstanceHeader from '@/components/settings/InstanceHeader.vue';
import SettingsCard from '@/components/settings/SettingsCard.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { formatDateTime } from '@/lib/format';
import { healthAmount, healthChange, levelLook, wordedText, writtenMoment } from '@/lib/tasks';
import type { AttentionItem, HealthGroup } from '@/types/generated';
import { Head } from '@inertiajs/vue3';
import { ArrowUpRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';

defineProps<{
    attention: AttentionItem[];
    /** When the maintenance checks last looked, so an empty list reads as checked. */
    checkedAt: string | null;
    /** What changed since a week before; a part not measured yet is left out. */
    sinceLastWeek: HealthGroup[];
}>();
</script>

<template>
    <AppLayout>
        <Head :title="trans('common.instance')" />

        <SettingsLayout>
            <div class="space-y-8">
                <InstanceHeader active="overview" />

                <SettingsCard :title="trans('tasks.needs_attention')">
                    <ul v-if="attention.length > 0" class="divide-line-subtle -my-1 divide-y">
                        <!-- A few short sentences (what it stops, what to do) read best as one paragraph, not a list. -->
                        <li v-for="(item, index) in attention" :key="index" class="flex items-start gap-3 py-4">
                            <component
                                :is="levelLook(item.level).icon"
                                :class="['mt-1 size-4 shrink-0', levelLook(item.level).tone]"
                                aria-hidden="true"
                            />
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5">
                                    <span class="text-ink text-base font-medium">{{ item.title }}</span>
                                    <span v-if="item.since" class="text-ink-muted text-sm whitespace-nowrap">
                                        {{ trans('tasks.since_time', { time: writtenMoment(item.since) }) }}
                                    </span>
                                </div>
                                <p v-if="item.details.length > 0" class="text-ink-muted mt-1 max-w-prose text-sm leading-relaxed">
                                    {{ item.details.map(wordedText).join(' ') }}
                                </p>
                                <Button v-if="item.link" size="sm" variant="outline" class="mt-3" as-child>
                                    <a :href="item.link.url" target="_blank" rel="noopener">
                                        {{ item.link.label }}
                                        <ArrowUpRight class="size-4" aria-hidden="true" />
                                    </a>
                                </Button>
                            </div>
                        </li>
                    </ul>
                    <p v-else class="text-ink-muted py-4 text-sm">
                        {{
                            checkedAt
                                ? trans('tasks.everything_works_checked_time', { time: formatDateTime(checkedAt) ?? '' })
                                : trans('tasks.nothing_needs_your_attention')
                        }}
                    </p>
                </SettingsCard>

                <SettingsCard v-if="sinceLastWeek.length > 0" :title="trans('tasks.since_last_week')">
                    <ul class="divide-line-subtle -my-1 divide-y">
                        <li v-for="group in sinceLastWeek" :key="group.title" class="py-4">
                            <div class="text-ink text-base font-medium">{{ group.title }}</div>
                            <!-- As a check's table reads: the names in one column, the value with its change beside it. -->
                            <dl class="mt-3 grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2 text-sm">
                                <template v-for="row in group.rows" :key="row.label">
                                    <dt class="text-ink">{{ row.label }}</dt>
                                    <dd class="flex min-w-0 flex-wrap items-center gap-x-2">
                                        <span class="text-ink-secondary tabular-nums">{{ healthAmount(row.unit, row.value) }}</span>
                                        <template v-if="healthChange(row) !== null">
                                            <Hairline />
                                            <span class="text-ink-muted tabular-nums">{{ healthChange(row) }}</span>
                                        </template>
                                    </dd>
                                </template>
                            </dl>
                        </li>
                    </ul>
                </SettingsCard>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
