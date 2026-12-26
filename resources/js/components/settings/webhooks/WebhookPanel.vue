<script setup lang="ts">
import LiveMessage from '@/components/LiveMessage.vue';
import SavingFieldset from '@/components/SavingFieldset.vue';
import SettingsSaveBar from '@/components/settings/SettingsSaveBar.vue';
import WebhookFields from '@/components/settings/webhooks/WebhookFields.vue';
import { ToggleSwitch } from '@/components/ui/toggle-switch';
import { confirm } from '@/composables/useConfirm';
import { useFollowedSwitch } from '@/composables/useFollowedSwitch';
import { useTestMessage } from '@/composables/useTestMessage';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { SETTINGS_CARD_CLASS } from '@/lib/ui';
import { changedWebhook, type SavedWebhookFormValues } from '@/lib/webhooks';
import type { OutgoingWebhookData, WebhookGroupOption } from '@/types/generated';
import { router, useForm } from '@inertiajs/vue3';
import { Webhook } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { toast } from 'vue-sonner';

/**
 * One saved webhook. Its form, the switch included, is saved from the bar
 * below, an address or a secret left empty keeping the saved one; the test
 * and removal act at once.
 */
const props = defineProps<{ webhook: OutgoingWebhookData; groups: WebhookGroupOption[]; labelMax: number; urlMax: number }>();

const saved = (): SavedWebhookFormValues => ({
    label: props.webhook.label,
    url: '',
    secret: '',
    events: [...props.webhook.events],
    enabled: props.webhook.enabled,
});

const form = useForm<SavedWebhookFormValues>(saved());

useFollowedSwitch(form, 'enabled', () => props.webhook.enabled);
useUnsavedChanges(() => form.isDirty);

const listening = computed(() =>
    props.groups
        .filter((group) => props.webhook.events.includes(group.code))
        .map((group) => group.label)
        .join(', '),
);

function save(): void {
    form.transform((values) => changedWebhook(values, props.webhook.enabled)).patch(
        route('settings.webhooks.update', { webhook: props.webhook.id }),
        {
            preserveScroll: true,
            onSuccess: () => {
                form.defaults(saved());
                form.reset();
                toast.success(trans('settings.saved_2'));
            },
        },
    );
}

function discard(): void {
    form.reset();
    form.clearErrors();
}

const {
    testing,
    sent: testSent,
    error: testError,
    send: sendTest,
} = useTestMessage(() => route('settings.webhooks.test', { webhook: props.webhook.id }));

async function remove(): Promise<void> {
    const confirmed = await confirm({ message: trans('settings.remove_this_webhook'), confirmLabel: trans('settings.remove') });

    if (confirmed) {
        router.delete(route('settings.webhooks.destroy', { webhook: props.webhook.id }), { preserveScroll: true });
    }
}
</script>

<template>
    <div :class="[SETTINGS_CARD_CLASS, 'space-y-4']">
        <div class="flex items-center gap-3">
            <span class="bg-surface-raised text-ink-secondary inline-flex size-10 shrink-0 items-center justify-center rounded-xl" aria-hidden="true">
                <Webhook class="size-5" />
            </span>
            <div class="min-w-0 flex-1">
                <div class="text-ink truncate text-base font-semibold">{{ props.webhook.label }}</div>
                <div v-if="props.webhook.label !== props.webhook.host" class="text-ink-muted truncate text-sm">{{ props.webhook.host }}</div>
            </div>
        </div>

        <p v-if="listening" class="text-ink-secondary text-sm">{{ listening }}</p>
        <p v-if="props.webhook.lastFailure" class="text-danger text-sm">{{ props.webhook.lastFailure }}</p>

        <SavingFieldset :processing="form.processing" class="min-w-0 space-y-4">
            <WebhookFields
                v-model="form"
                saved
                :id-prefix="`webhook-${props.webhook.id}`"
                :groups="props.groups"
                :new-secret="props.webhook.newSecret"
                :label-max="props.labelMax"
                :url-max="props.urlMax"
                :errors="form.errors"
            />

            <label class="flex items-center justify-between gap-3">
                <span class="text-ink text-sm">{{ trans('settings.deliver_to_this_webhook') }}</span>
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
