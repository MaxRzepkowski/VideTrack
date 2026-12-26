<script setup lang="ts">
import ExactTime from '@/components/ExactTime.vue';
import SavingFieldset from '@/components/SavingFieldset.vue';
import SettingsSaveBar from '@/components/settings/SettingsSaveBar.vue';
import { ToggleSwitch } from '@/components/ui/toggle-switch';
import { confirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { relativeTime } from '@/lib/dates';
import { importPace } from '@/lib/integrations';
import type { ConnectDef, ConnectionCard } from '@/types/integrations';
import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { watch } from 'vue';
import { toast } from 'vue-sonner';

/** An account an import source reads through: whose it is, whether it imports by itself, and letting it go. */
const props = defineProps<{ connect: ConnectDef; connection: ConnectionCard }>();

// Auto-import follows the settings rule: an explicit save.
const settings = useForm({ auto_import: props.connection.autoImport });

useUnsavedChanges(() => settings.isDirty);

watch(
    () => props.connection.autoImport,
    (autoImport) => {
        settings.defaults({ auto_import: autoImport });
        settings.reset();
    },
);

function save(): void {
    settings.patch(route('settings.connections.update', { connection: props.connection.id }), {
        preserveScroll: true,
        onSuccess: () => {
            settings.defaults();
            toast.success(trans('settings.saved_2'));
        },
    });
}

async function disconnect(): Promise<void> {
    const confirmed = await confirm({
        message: trans('import.disconnect_service_nothing_imported_so_far', { service: props.connect.name }),
        confirmLabel: trans('common.disconnect'),
    });

    if (!confirmed) {
        return;
    }

    router.delete(route('settings.connections.destroy', { connection: props.connection.id }), { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <p class="text-ink text-sm">
                {{ trans('import.connected_as_account', { account: props.connection.account ?? props.connect.name }) }}
            </p>
            <button type="button" class="text-danger text-sm font-medium hover:underline" @click="disconnect">
                {{ trans('common.disconnect') }}
            </button>
        </div>

        <SavingFieldset :processing="settings.processing" class="min-w-0">
            <label class="flex items-center justify-between gap-3">
                <span class="min-w-0">
                    <span class="text-ink block text-sm">{{ trans('import.import_automatically') }}</span>
                    <span class="text-ink-muted block text-sm">{{ importPace(props.connect.autoImportMinutes) }}</span>
                </span>
                <ToggleSwitch v-model="settings.auto_import" />
            </label>
        </SavingFieldset>

        <ExactTime v-if="props.connection.lastImportedAt" :at="props.connection.lastImportedAt" class="text-ink-muted block text-sm">
            {{ trans('import.last_import_time', { time: relativeTime(props.connection.lastImportedAt) ?? '' }) }}
        </ExactTime>
        <p v-if="props.connection.lastError" class="text-danger text-sm">{{ props.connection.lastError }}</p>

        <SettingsSaveBar placement="card" :dirty="settings.isDirty" :processing="settings.processing" @save="save" @discard="settings.reset()" />
    </div>
</template>
