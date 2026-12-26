<script setup lang="ts">
import ExactTime from '@/components/ExactTime.vue';
import InputError from '@/components/InputError.vue';
import SavingFieldset from '@/components/SavingFieldset.vue';
import CopyField from '@/components/settings/CopyField.vue';
import DeliveryLog from '@/components/settings/integrations/DeliveryLog.vue';
import SettingsSaveBar from '@/components/settings/SettingsSaveBar.vue';
import { Label } from '@/components/ui/label';
import { ToggleSwitch } from '@/components/ui/toggle-switch';
import { confirm } from '@/composables/useConfirm';
import { useFollowedSwitch } from '@/composables/useFollowedSwitch';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { relativeTime } from '@/lib/dates';
import { SETTINGS_FIELD_CLASS, SETTINGS_LABEL_CLASS } from '@/lib/ui';
import type { ScrobbleSourceData, WebhookEndpointData } from '@/types/integrations';
import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { toast } from 'vue-sonner';

/**
 * One address and what has come in through it. Deliberately flat: an input,
 * two fields, a row of actions and the log — no boxes inside boxes and no
 * status pills, which turn a page that should read like settings into a
 * dashboard.
 */
const props = defineProps<{ source: ScrobbleSourceData; endpoint: WebhookEndpointData }>();

const form = useForm({
    label: props.endpoint.label ?? '',
    enabled: props.endpoint.enabled,
    server_username: props.endpoint.serverUsername ?? '',
});

useFollowedSwitch(form, 'enabled', () => props.endpoint.enabled);
useUnsavedChanges(() => form.isDirty);

function save(): void {
    // The switch goes only when it was moved, so a page left open does not turn
    // on an address turned off elsewhere.
    form.transform(({ enabled, ...rest }) => ({ ...rest, ...(enabled === props.endpoint.enabled ? {} : { enabled }) })).patch(
        route('settings.integrations.update', { endpoint: props.endpoint.id }),
        {
            preserveScroll: true,
            onSuccess: () => {
                form.defaults().reset();
                toast.success(trans('settings.saved_2'));
            },
        },
    );
}

function discard(): void {
    form.reset();
    form.clearErrors();
}

function runTest(): void {
    router.post(route('settings.integrations.test', { endpoint: props.endpoint.id }), {}, { preserveScroll: true, only: ['page'] });
}

async function rotate(): Promise<void> {
    const confirmed = await confirm({
        message: trans('integrations.give_this_endpoint_a_new_address'),
        confirmLabel: trans('integrations.new_address'),
    });

    if (!confirmed) {
        return;
    }

    router.post(route('settings.integrations.rotate', { endpoint: props.endpoint.id }), {}, { preserveScroll: true });
}

async function disconnect(): Promise<void> {
    const confirmed = await confirm({
        message: trans('integrations.disconnect_this_endpoint_its_address_and'),
        confirmLabel: trans('common.disconnect'),
    });

    if (!confirmed) {
        return;
    }

    router.delete(route('settings.integrations.destroy', { endpoint: props.endpoint.id }), { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-4">
        <CopyField
            :id="`url-${props.endpoint.id}`"
            :value="props.endpoint.url"
            :label="trans('integrations.address_for_your_server')"
            :failure="trans('common.could_not_copy_the_link')"
        />

        <p v-if="props.endpoint.loopback" class="text-status-onhold -mt-2 text-sm">
            {{ trans('integrations.a_server_running_in_its_own') }}
        </p>

        <SavingFieldset :processing="form.processing" class="min-w-0 space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid content-start gap-2">
                    <Label :for="`label-${props.endpoint.id}`" :class="SETTINGS_LABEL_CLASS">{{ trans('common.name') }}</Label>
                    <input
                        :id="`label-${props.endpoint.id}`"
                        v-model="form.label"
                        type="text"
                        :maxlength="props.source.labelMax"
                        :placeholder="trans('integrations.living_room')"
                        :class="[SETTINGS_FIELD_CLASS, 'w-full']"
                    />
                    <InputError :field="`label-${props.endpoint.id}`" :message="form.errors.label" />
                </div>

                <div class="grid content-start gap-2">
                    <Label :for="`username-${props.endpoint.id}`" :class="SETTINGS_LABEL_CLASS">{{
                        trans('integrations.account_on_the_server')
                    }}</Label>
                    <input
                        :id="`username-${props.endpoint.id}`"
                        v-model="form.server_username"
                        type="text"
                        :maxlength="props.source.usernameMax"
                        autocomplete="off"
                        :placeholder="trans('integrations.every_account')"
                        :class="[SETTINGS_FIELD_CLASS, 'w-full']"
                    />
                    <InputError :field="`username-${props.endpoint.id}`" :message="form.errors.server_username" />
                </div>
            </div>

            <label class="flex items-center justify-between gap-3">
                <span class="text-ink text-sm">{{ trans('integrations.accept_deliveries') }}</span>
                <ToggleSwitch v-model="form.enabled" />
            </label>
        </SavingFieldset>

        <p v-if="props.endpoint.lastError" class="text-danger text-sm">{{ props.endpoint.lastError }}</p>

        <SettingsSaveBar placement="card" :dirty="form.isDirty" :processing="form.processing" @save="save" @discard="discard" />

        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <ExactTime v-if="props.endpoint.lastReceivedAt" :at="props.endpoint.lastReceivedAt" class="text-ink-muted text-sm">
                {{ trans('integrations.last_delivery_time', { time: relativeTime(props.endpoint.lastReceivedAt) ?? '' }) }}
            </ExactTime>
            <span v-else class="text-ink-muted text-sm">{{ trans('integrations.nothing_has_arrived_yet') }}</span>

            <div class="flex flex-wrap gap-4">
                <button v-if="props.source.canTest" type="button" class="text-brand-soft text-sm font-medium hover:underline" @click="runTest">
                    {{ trans('integrations.send_a_sample_through') }}
                </button>
                <button type="button" class="text-brand-soft text-sm font-medium hover:underline" @click="rotate">
                    {{ trans('integrations.new_address') }}
                </button>
                <button type="button" class="text-danger text-sm font-medium hover:underline" @click="disconnect">
                    {{ trans('common.disconnect') }}
                </button>
            </div>
        </div>

        <DeliveryLog v-if="props.endpoint.deliveries.length > 0" :deliveries="props.endpoint.deliveries" />
    </div>
</template>
