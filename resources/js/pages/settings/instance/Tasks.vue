<script setup lang="ts">
import InstanceHeader from '@/components/settings/InstanceHeader.vue';
import RecentRunsCard from '@/components/settings/tasks/RecentRunsCard.vue';
import ScheduleCard from '@/components/settings/tasks/ScheduleCard.vue';
import { usePolledWhile } from '@/composables/usePolledWhile';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import type { TasksPage } from '@/types/generated';
import { hasWorkUnderWay } from '@/lib/tasks';
import { Head } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';

const props = defineProps<{ page: TasksPage }>();

// The page as last asked for: its props, until a poll brings newer ones, and
// its props again after every visit (running a task, clearing). While a run
// is under way it is asked for again, so a run's summary visibly moves and a
// task's "Run now" comes back once its run is over.
const polled = usePolledWhile(
    () => props.page,
    () => route('settings.tasks.page'),
    hasWorkUnderWay,
);
</script>

<template>
    <AppLayout>
        <Head :title="trans('common.instance')" />

        <SettingsLayout>
            <div class="space-y-8">
                <InstanceHeader active="tasks" />

                <ScheduleCard :schedule="polled.schedule" />
                <RecentRunsCard :runs="polled.runs" :can-clear="polled.canClear" />
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
