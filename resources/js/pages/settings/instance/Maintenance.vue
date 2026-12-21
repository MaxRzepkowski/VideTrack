<script setup lang="ts">
import ExactTime from '@/components/ExactTime.vue';
import Hairline from '@/components/Hairline.vue';
import LiveMessage from '@/components/LiveMessage.vue';
import MetaLine from '@/components/MetaLine.vue';
import InstanceHeader from '@/components/settings/InstanceHeader.vue';
import SettingsCard from '@/components/settings/SettingsCard.vue';
import { Button } from '@/components/ui/button';
import { usePolledWhile } from '@/composables/usePolledWhile';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { relativeTime } from '@/lib/dates';
import { formatDateTime } from '@/lib/format';
import { isUnderWay, levelLook, statusLook, wordedText } from '@/lib/tasks';
import type { MaintenanceCheckEntry, MaintenanceCheckLine } from '@/types/generated';
import { Head, router } from '@inertiajs/vue3';
import { LoaderCircle, Play } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref, watch } from 'vue';

const props = defineProps<{ checks: MaintenanceCheckEntry[] }>();

// While a check is queued or at work its row asks again until it ends.
const polled = usePolledWhile(
    () => ({ checks: props.checks }),
    () => route('settings.instance.checks.index'),
    (list) => list.checks.some((check) => isUnderWay(check.status)),
);

// Run a check on demand; the row disables while it dispatches and then while
// the check is under way.
const running = ref<Set<string>>(new Set());

function runNow(code: string): void {
    if (running.value.has(code)) {
        return;
    }

    running.value.add(code);
    awaited.set(code, false);

    router.post(
        route('settings.instance.checks.run'),
        { code },
        {
            preserveScroll: true,
            only: ['checks'],
            onFinish: () => running.value.delete(code),
        },
    );
}

// The outcome of a check run from here is said aloud, as the row only
// changes in place while the page asks again. A check counts as ended once it
// has been seen under way, so the outcome of its previous run is not taken for it.
const awaited = new Map<string, boolean>();
const outcome = ref<string | null>(null);

watch(polled, (list) => {
    for (const check of list.checks) {
        if (!awaited.has(check.code)) {
            continue;
        }

        if (isUnderWay(check.status)) {
            awaited.set(check.code, true);
        } else if (awaited.get(check.code) && check.status) {
            awaited.delete(check.code);
            outcome.value = trans('tasks.check_ended', { check: check.label, status: statusLook(check.status).label });
        }
    }
});

// A line about one of several named things (a provider) stands in the
// check's table; any other line reads as a sentence of its own.
function named(check: MaintenanceCheckEntry): MaintenanceCheckLine[] {
    return check.lines.filter((line) => line.label !== null);
}

function sentences(check: MaintenanceCheckEntry): MaintenanceCheckLine[] {
    return check.lines.filter((line) => line.label === null);
}

function busy(check: MaintenanceCheckEntry): boolean {
    return running.value.has(check.code) || isUnderWay(check.status);
}
</script>

<template>
    <AppLayout>
        <Head :title="trans('common.instance')" />

        <SettingsLayout>
            <div class="space-y-8">
                <InstanceHeader active="maintenance" />

                <LiveMessage class="sr-only" :message="outcome" />

                <SettingsCard :title="trans('tasks.maintenance')">
                    <p v-if="polled.checks.length === 0" class="text-ink-muted py-4 text-center text-sm">
                        {{ trans('tasks.no_maintenance_checks') }}
                    </p>

                    <ul v-else class="divide-line-subtle -my-1 divide-y">
                        <li v-for="check in polled.checks" :key="check.code" class="flex flex-wrap items-start gap-x-6 gap-y-3 py-4">
                            <div class="min-w-0 flex-1 basis-56">
                                <div class="text-ink text-base font-medium">{{ check.label }}</div>
                                <MetaLine :parts="[trans(check.frequency)]" class="text-ink-muted mt-0.5 text-sm" wrap />

                                <!-- Where it stands, as a scheduled task's last run reads. -->
                                <div class="mt-1 flex flex-wrap items-center gap-x-2 text-sm">
                                    <template v-if="check.status === 'started'">
                                        <LoaderCircle :class="['size-4 shrink-0 animate-spin', statusLook('started').tone]" aria-hidden="true" />
                                        <span :class="statusLook('started').tone">
                                            {{ trans('tasks.running_since_time', { time: formatDateTime(check.startedAt) ?? '' }) }}
                                        </span>
                                    </template>
                                    <template v-else-if="check.status">
                                        <component
                                            :is="statusLook(check.status).icon"
                                            :class="['size-4 shrink-0', statusLook(check.status).tone]"
                                            aria-hidden="true"
                                        />
                                        <span :class="statusLook(check.status).tone">{{ statusLook(check.status).label }}</span>
                                        <template v-if="check.checkedAt">
                                            <Hairline />
                                            <ExactTime :at="check.checkedAt" class="text-ink-muted">
                                                {{ trans('tasks.checked_time', { time: relativeTime(check.checkedAt) ?? '' }) }}
                                            </ExactTime>
                                        </template>
                                    </template>
                                    <span v-else class="text-ink-faint">{{ trans('tasks.not_checked_yet') }}</span>
                                </div>

                                <p v-if="check.error" class="text-danger mt-2 text-sm">{{ check.error }}</p>

                                <!-- Named things side by side, their names in one column, as a table reads;
                                     colour and an icon only for what is not well. -->
                                <dl v-if="named(check).length > 0" class="mt-3 grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2 text-sm">
                                    <template v-for="(line, index) in named(check)" :key="index">
                                        <dt class="text-ink">{{ line.label }}</dt>
                                        <dd class="min-w-0">
                                            <span v-if="line.level === 'ok'" class="text-ink-muted">{{
                                                line.state ? wordedText(line.state) : ''
                                            }}</span>
                                            <span v-else :class="['flex items-start gap-1.5', levelLook(line.level).tone]">
                                                <component :is="levelLook(line.level).icon" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                                {{ line.state ? wordedText(line.state) : '' }}
                                            </span>
                                            <p v-for="(detail, at) in line.details" :key="at" class="text-ink-muted">{{ wordedText(detail) }}</p>
                                        </dd>
                                    </template>
                                </dl>

                                <ul v-if="sentences(check).length > 0" class="mt-3 space-y-2 text-sm">
                                    <li v-for="(line, index) in sentences(check)" :key="index" class="flex items-start gap-2">
                                        <component
                                            :is="levelLook(line.level).icon"
                                            v-if="line.level !== 'ok'"
                                            :class="['mt-0.5 size-4 shrink-0', levelLook(line.level).tone]"
                                            aria-hidden="true"
                                        />
                                        <div class="min-w-0">
                                            <span :class="line.level === 'ok' ? 'text-ink-muted' : levelLook(line.level).tone">{{
                                                wordedText(line.line)
                                            }}</span>
                                            <p v-for="(detail, at) in line.details" :key="at" class="text-ink-muted">{{ wordedText(detail) }}</p>
                                        </div>
                                    </li>
                                </ul>
                            </div>
                            <Button type="button" variant="outline" size="sm" class="shrink-0" :busy="busy(check)" @click="runNow(check.code)">
                                <LoaderCircle v-if="busy(check)" class="animate-spin" aria-hidden="true" />
                                <Play v-else aria-hidden="true" />
                                {{ busy(check) ? trans('tasks.running') : trans('tasks.run_now') }}
                            </Button>
                        </li>
                    </ul>
                </SettingsCard>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
