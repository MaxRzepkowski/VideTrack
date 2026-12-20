<script setup lang="ts">
import SavingFieldset from '@/components/SavingFieldset.vue';
import HeadingSmall from '@/components/HeadingSmall.vue';
import SettingsCard from '@/components/settings/SettingsCard.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSaveBar from '@/components/settings/SettingsSaveBar.vue';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { signedInUser } from '@/lib/pageContext';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { SETTINGS_FIELD_CLASS } from '@/lib/ui';
import { Head, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import { toast } from 'vue-sonner';

// An account made through an identity provider sets its first password
// with nothing to confirm it by. The page exists only where passwords sign
// in, so signing in with one here means having one.
const hasPassword = signedInUser().password_sign_in;

const passwordInput = ref<HTMLInputElement | null>(null);
const currentPasswordInput = ref<HTMLInputElement | null>(null);

const form = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

useUnsavedChanges(() => form.isDirty);

function discard(): void {
    form.reset();
    form.clearErrors();
}

function submit(): void {
    if (!form.isDirty || form.processing) {
        return;
    }

    form.put(route('settings.password.update'), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            toast.success(trans('settings.saved_2'));
        },
        // A refused password is cleared and its field takes the caret, so the
        // next attempt starts from an empty box.
        onError: (errors) => {
            if (errors.password) {
                form.reset('password', 'password_confirmation');
                passwordInput.value?.focus();
            }

            if (errors.current_password) {
                form.reset('current_password');
                currentPasswordInput.value?.focus();
            }
        },
    });
}
</script>

<template>
    <AppLayout>
        <Head :title="trans('common.password')" />

        <SettingsLayout>
            <form class="space-y-6" @submit.prevent="submit">
                <SavingFieldset :processing="form.processing" class="min-w-0 space-y-6">
                    <HeadingSmall
                        :title="hasPassword ? trans('settings.update_password') : trans('settings.set_password')"
                        :description="hasPassword ? trans('settings.ensure_your_account_is_using_a') : trans('settings.set_a_password_to_log_in')"
                    />

                    <SettingsCard>
                        <template v-if="hasPassword">
                            <SettingsRow :title="trans('settings.current_password')" for="current_password" :error="form.errors.current_password">
                                <input
                                    id="current_password"
                                    ref="currentPasswordInput"
                                    v-model="form.current_password"
                                    type="password"
                                    autocomplete="current-password"
                                    :class="[SETTINGS_FIELD_CLASS, 'block w-full']"
                                />
                            </SettingsRow>
                        </template>
                        <SettingsRow :title="trans('settings.new_password')" for="password" :error="form.errors.password">
                            <input
                                id="password"
                                ref="passwordInput"
                                v-model="form.password"
                                type="password"
                                autocomplete="new-password"
                                :class="[SETTINGS_FIELD_CLASS, 'block w-full']"
                            />
                        </SettingsRow>
                        <SettingsRow :title="trans('common.confirm_password')" for="password_confirmation" :error="form.errors.password_confirmation">
                            <input
                                id="password_confirmation"
                                v-model="form.password_confirmation"
                                type="password"
                                autocomplete="new-password"
                                :class="[SETTINGS_FIELD_CLASS, 'block w-full']"
                            />
                        </SettingsRow>
                    </SettingsCard>
                </SavingFieldset>
                <SettingsSaveBar :dirty="form.isDirty" :processing="form.processing" @save="submit" @discard="discard" />
            </form>
        </SettingsLayout>
    </AppLayout>
</template>
