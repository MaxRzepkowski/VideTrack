<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { signedInUser } from '@/lib/pageContext';
import { SETTINGS_FIELD_CLASS, SETTINGS_LABEL_CLASS } from '@/lib/ui';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';

/**
 * What confirms a change that hands the account over or cannot be undone:
 * the password where it is the viewer's way in, otherwise their username
 * typed out.
 */
const props = defineProps<{
    idPrefix: string;
    errors: { password?: string; username?: string };
}>();

const password = defineModel<string>('password', { required: true });
const username = defineModel<string>('username', { required: true });

const viewer = signedInUser();

const input = ref<HTMLInputElement | null>(null);

defineExpose({ focus: () => input.value?.focus() });
</script>

<template>
    <div v-if="viewer.password_sign_in" class="grid gap-2">
        <Label :for="`${props.idPrefix}-password`" class="sr-only">{{ trans('common.password') }}</Label>
        <input
            :id="`${props.idPrefix}-password`"
            ref="input"
            v-model="password"
            type="password"
            name="password"
            :placeholder="trans('common.password')"
            :class="[SETTINGS_FIELD_CLASS, 'w-full']"
        />
        <InputError :field="`${props.idPrefix}-password`" :message="props.errors.password" />
    </div>
    <div v-else class="grid gap-2">
        <Label :for="`${props.idPrefix}-username`" :class="SETTINGS_LABEL_CLASS">{{
            trans('settings.type_your_username_to_confirm', { username: viewer.username })
        }}</Label>
        <input
            :id="`${props.idPrefix}-username`"
            ref="input"
            v-model="username"
            type="text"
            name="username"
            autocomplete="off"
            autocapitalize="none"
            spellcheck="false"
            :class="[SETTINGS_FIELD_CLASS, 'w-full']"
        />
        <InputError :field="`${props.idPrefix}-username`" :message="props.errors.username" />
    </div>
</template>
