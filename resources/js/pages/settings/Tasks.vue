<script setup lang="ts">
import HeadingSmall from '@/components/HeadingSmall.vue';
import RecentRunsCard from '@/components/settings/tasks/RecentRunsCard.vue';
import { usePolledWhile } from '@/composables/usePolledWhile';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import type { TasksPage } from '@/types/generated';
import { hasWorkUnderWay } from '@/lib/tasks';
import { Head } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';

// A user's own runs; an admin's, with the schedule, are a tab of the Instance page.
const props = defineProps<{ page: TasksPage }>();

// The runs as last asked for: the page's, until a poll brings newer ones,
// and the page's again after every visit (clearing). While a run is under
// way (an import in progress) they are asked for again, so its summary
// visibly moves.
const polled = usePolledWhile(
    () => props.page,
    () => route('settings.tasks.page'),
    hasWorkUnderWay,
);
</script>

<template>
    <AppLayout>
        <Head :title="trans('common.tasks')" />

        <SettingsLayout>
            <div class="space-y-8">
                <HeadingSmall :title="trans('common.tasks')" :description="trans('tasks.background_task_runs_and_the_recurring')" />

                <RecentRunsCard :runs="polled.runs" :can-clear="polled.canClear" />
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
