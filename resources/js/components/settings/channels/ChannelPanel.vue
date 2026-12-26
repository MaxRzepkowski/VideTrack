<script setup lang="ts">
import LiveMessage from '@/components/LiveMessage.vue';
import SavingFieldset from '@/components/SavingFieldset.vue';
import InputError from '@/components/InputError.vue';
import ServiceLogo from '@/components/ServiceLogo.vue';
import CredentialFields from '@/components/settings/CredentialFields.vue';
import SettingsSaveBar from '@/components/settings/SettingsSaveBar.vue';
import { Label } from '@/components/ui/label';
import { ToggleSwitch } from '@/components/ui/toggle-switch';
import { confirm } from '@/composables/useConfirm';
import { useFollowedSwitch } from '@/composables/useFollowedSwitch';
import { useTestMessage } from '@/composables/useTestMessage';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { channelModes, configError, savedConfig } from '@/lib/channels';
import { SETTINGS_CARD_CLASS, SETTINGS_FIELD_CLASS, SETTINGS_LABEL_CLASS } from '@/lib/ui';
import type { ChannelData, ChannelKindData } from '@/types/generated';
import { router, useForm } from '@inertiajs/vue3';
import { Check, Bell } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { nextTick, ref, useTemplateRef } from 'vue';
import { toast } from 'vue-sonner';

/**
 * One saved channel. Its name, mode, address and whether it is on are a form
 * saved from the bar below; the test and removal act at once. Without its kind
 * (the instance cannot list its services just now) the address cannot be
 * changed, the rest can.
 */
const props = defineProps<{ channel: ChannelData; kind: ChannelKindData | null; labelMax: number; digestHour: number }>();

const form = useForm({
    label: props.channel.label,
    mode: props.channel.mode,
    enabled: props.channel.enabled,
    config: savedConfig(props.kind?.fields ?? [], props.channel.values),
});

useFollowedSwitch(form, 'enabled', () => props.channel.enabled);
useUnsavedChanges(() => form.isDirty);

// The fields open on request: the plain values filled in, the secrets empty.
const editingSettings = ref(false);

const settingsFields = useTemplateRef<InstanceType<typeof CredentialFields>>('settingsFields');

// The button goes away with the fields it opens: the cursor goes to the first of them.
function editSettings(): void {
    editingSettings.value = true;
    void nextTick(() => settingsFields.value?.focus());
}

function save(): void {
    // A new address goes whole, and only when the user opened the fields for
    // one; the switch only when it was moved, so a page left open does not turn
    // on a channel turned off elsewhere.
    form.transform(({ config, enabled, ...rest }) => ({
        ...rest,
        ...(enabled === props.channel.enabled ? {} : { enabled }),
        ...(editingSettings.value ? { config } : {}),
    })).patch(route('settings.channels.update', { channel: props.channel.id }), {
        preserveScroll: true,
        onSuccess: () => {
            // The page now holds what was saved: the plain values again, the secrets empty.
            form.config = savedConfig(props.kind?.fields ?? [], props.channel.values);
            form.defaults();
            editingSettings.value = false;
            toast.success(trans('settings.saved_2'));
        },
    });
}

function discard(): void {
    form.reset();
    form.clearErrors();
    editingSettings.value = false;
}

const {
    testing,
    sent: testSent,
    error: testError,
    send: sendTest,
} = useTestMessage(() => route('settings.channels.test', { channel: props.channel.id }));

async function remove(): Promise<void> {
    const confirmed = await confirm({
        message: trans('settings.remove_this_channel_notifications_stop_going'),
        confirmLabel: trans('settings.remove'),
    });

    if (confirmed) {
        router.delete(route('settings.channels.destroy', { channel: props.channel.id }), { preserveScroll: true });
    }
}
</script>

<template>
    <div :class="[SETTINGS_CARD_CLASS, 'space-y-4']">
        <div class="flex items-center gap-3">
            <ServiceLogo :code="props.channel.kind" :fallback="Bell" class="h-10 max-w-28" />
            <div class="min-w-0 flex-1">
                <div class="text-ink truncate text-base font-semibold">{{ props.channel.label }}</div>
                <div v-if="props.channel.kindLabel && props.channel.label !== props.channel.kindLabel" class="text-ink-muted text-sm">
                    {{ props.channel.kindLabel }}
                </div>
            </div>
        </div>

        <p v-if="props.channel.lastFailure" class="text-danger text-sm">{{ props.channel.lastFailure }}</p>

        <SavingFieldset :processing="form.processing" class="min-w-0 space-y-4">
            <div class="grid gap-2">
                <Label :for="`channel-${props.channel.id}-label`" :class="SETTINGS_LABEL_CLASS">{{ trans('common.name') }}</Label>
                <input
                    :id="`channel-${props.channel.id}-label`"
                    v-model="form.label"
                    type="text"
                    :maxlength="props.labelMax"
                    :placeholder="props.channel.kindLabel ?? ''"
                    :class="[SETTINGS_FIELD_CLASS, 'w-full']"
                />
                <InputError :field="`channel-${props.channel.id}-label`" :message="form.errors.label" />
            </div>

            <!-- A kind with nothing to fill in says what it does instead of offering settings to edit. -->
            <template v-if="props.kind && props.kind.fields.length === 0">
                <p v-if="props.kind.note" class="text-ink-muted text-sm">{{ props.kind.note }}</p>
            </template>
            <template v-else-if="props.kind">
                <CredentialFields
                    v-if="editingSettings"
                    ref="settingsFields"
                    v-model="form.config"
                    keeps-secrets
                    :fields="props.kind.fields"
                    :id-prefix="`channel-${props.channel.id}`"
                    :error-of="(key) => configError(form.errors, key)"
                />
                <InputError v-if="editingSettings" :message="form.errors.config" />
                <span v-if="!editingSettings" :class="[SETTINGS_LABEL_CLASS, 'block']">{{ trans('settings.service_settings') }}</span>
                <div v-if="!editingSettings" class="-mt-1 flex items-center justify-between gap-4">
                    <span class="text-ink-muted inline-flex items-center gap-1.5 text-sm">
                        <Check class="text-success size-4" aria-hidden="true" />
                        {{ trans('settings.saved_settings') }}
                    </span>
                    <div class="flex flex-wrap gap-4">
                        <a
                            v-if="props.kind.setupUrl"
                            :href="props.kind.setupUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="text-brand-soft text-sm font-medium hover:underline"
                        >
                            {{ trans('common.how_to_set_it_up') }}
                        </a>
                        <button type="button" class="text-brand-soft text-sm font-medium hover:underline" @click="editSettings">
                            {{ trans('settings.edit_settings') }}
                        </button>
                    </div>
                </div>
            </template>

            <div class="grid gap-2">
                <Label :for="`channel-${props.channel.id}-mode`" :class="SETTINGS_LABEL_CLASS">{{ trans('settings.delivery') }}</Label>
                <select :id="`channel-${props.channel.id}-mode`" v-model="form.mode" :class="[SETTINGS_FIELD_CLASS, 'w-full']">
                    <option v-for="choice in channelModes(props.digestHour)" :key="choice.value" :value="choice.value">{{ choice.label }}</option>
                </select>
                <InputError :field="`channel-${props.channel.id}-mode`" :message="form.errors.mode" />
            </div>

            <label class="flex items-center justify-between gap-3">
                <span class="text-ink text-sm">{{ trans('settings.deliver_to_this_channel') }}</span>
                <ToggleSwitch v-model="form.enabled" />
            </label>
        </SavingFieldset>

        <SettingsSaveBar placement="card" :dirty="form.isDirty" :processing="form.processing" @save="save" @discard="discard" />

        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <LiveMessage class="text-ink-muted text-sm" :message="testSent ? trans('settings.test_message_sent') : null" />
            <LiveMessage class="text-danger text-sm" :message="testSent ? null : testError" urgent />
            <div class="ml-auto flex flex-wrap gap-4">
                <button
                    v-busy="testing"
                    type="button"
                    class="text-brand-soft text-sm font-medium hover:underline aria-busy:opacity-50"
                    @click="sendTest"
                >
                    {{ testing ? trans('settings.sending') : trans('settings.send_a_test_message') }}
                </button>
                <button type="button" class="text-danger text-sm font-medium hover:underline" @click="remove">
                    {{ trans('settings.remove') }}
                </button>
            </div>
        </div>
    </div>
</template>
