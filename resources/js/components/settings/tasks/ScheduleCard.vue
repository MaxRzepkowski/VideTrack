<script setup lang="ts">
import ExactTime from '@/components/ExactTime.vue';
import Hairline from '@/components/Hairline.vue';
import MetaLine from '@/components/MetaLine.vue';
import SettingsCard from '@/components/settings/SettingsCard.vue';
import { Button } from '@/components/ui/button';
import { relativeTime } from '@/lib/dates';
import { formatDateTime } from '@/lib/format';
import { isUnderWay, statusLook } from '@/lib/tasks';
import type { ScheduleEntry } from '@/types/generated';
import { router } from '@inertiajs/vue3';
import { LoaderCircle, Play } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';

// Null only on a page that has no schedule to show.
defineProps<{ schedule: ScheduleEntry[] | null }>();

// Run a scheduled task on demand; the button disables while it dispatches
// and while a run of the task is queued or at work, which the server would
// not queue another beside (the page polls until it ends).
const running = ref<Set<string>>(new Set());

function busy(entry: ScheduleEntry): boolean {
    return running.value.has(entry.name) || isUnderWay(entry.lastStatus);
}

function runNow(name: string): void {
    if (running.value.has(name)) {
        return;
    }

    running.value.add(name);

    router.post(
        route('settings.tasks.run'),
        { name },
        {
            preserveScroll: true,
            only: ['page'],
            onFinish: () => running.value.delete(name),
        },
    );
}
</script>

<template>
    <SettingsCard :title="trans('tasks.scheduled_tasks')">
        <ul class="divide-line-subtle -my-1 divide-y">
            <li v-for="entry in schedule" :key="entry.name" class="flex flex-wrap items-center gap-x-6 gap-y-3 py-4">
                <div class="min-w-0 flex-1 basis-56">
                    <div class="text-ink text-base font-medium">{{ entry.label }}</div>
                    <MetaLine
                        :parts="[trans(entry.frequency), trans('tasks.next_run_time', { time: formatDateTime(entry.nextRunAt) ?? '' })]"
                        class="text-ink-muted mt-0.5 text-sm"
                        wrap
                    />
                    <!-- Where it stands, as a maintenance check reads. -->
                    <div class="mt-1 flex flex-wrap items-center gap-x-2 text-sm">
                        <template v-if="entry.runningSince">
                            <LoaderCircle :class="['size-4 shrink-0 animate-spin', statusLook('started').tone]" aria-hidden="true" />
                            <span :class="statusLook('started').tone">
                                {{ trans('tasks.running_since_time', { time: formatDateTime(entry.runningSince) ?? '' }) }}
                            </span>
                        </template>
                        <template v-else-if="entry.lastRunAt">
                            <template v-if="entry.lastStatus">
                                <component
                                    :is="statusLook(entry.lastStatus).icon"
                                    :class="[
                                        'size-4 shrink-0',
                                        statusLook(entry.lastStatus).tone,
                                        { 'animate-spin': statusLook(entry.lastStatus).spin },
                                    ]"
                                    aria-hidden="true"
                                />
                                <span :class="statusLook(entry.lastStatus).tone">{{ statusLook(entry.lastStatus).label }}</span>
                                <Hairline />
                            </template>
                            <ExactTime :at="entry.lastRunAt" class="text-ink-muted">
                                {{ trans('tasks.last_run_time', { time: relativeTime(entry.lastRunAt) ?? '' }) }}
                            </ExactTime>
                        </template>
                        <span v-else class="text-ink-faint">{{ trans('tasks.never_run_yet') }}</span>
                    </div>
                </div>
                <Button type="button" variant="outline" size="sm" class="shrink-0" :busy="busy(entry)" @click="runNow(entry.name)">
                    <LoaderCircle v-if="busy(entry)" class="animate-spin" aria-hidden="true" />
                    <Play v-else aria-hidden="true" />
                    {{ busy(entry) ? trans('tasks.running') : trans('tasks.run_now') }}
                </Button>
            </li>
        </ul>
    </SettingsCard>
</template>
