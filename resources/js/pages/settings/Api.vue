<script setup lang="ts">
import HeadingSmall from '@/components/HeadingSmall.vue';
import SavingFieldset from '@/components/SavingFieldset.vue';
import MetaLine from '@/components/MetaLine.vue';
import CopyField from '@/components/settings/CopyField.vue';
import SettingsCard from '@/components/settings/SettingsCard.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import { Button } from '@/components/ui/button';
import { ToggleSwitch } from '@/components/ui/toggle-switch';
import { confirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { relativeTime } from '@/lib/dates';
import { formatDateTime } from '@/lib/format';
import { SETTINGS_FIELD_CLASS } from '@/lib/ui';
import type { ApiTokenItem, TokenAbility } from '@/types/generated';
import { Head, router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';

const props = defineProps<{
    tokens: ApiTokenItem[];
    createdToken: string | null;
    /** How long a token's name may be. */
    nameMax: number;
    docsUrl: string;
    mcpUrl: string | null;
}>();

const form = useForm({
    name: '',
    write: false,
    expires_at: '',
});

useUnsavedChanges(() => form.isDirty);

function create(): void {
    form.post(route('settings.api-tokens.store'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

async function revoke(token: ApiTokenItem): Promise<void> {
    const confirmed = await confirm({
        message: trans('integrations.revoke_name_anything_using_this_token', { name: token.name }),
        confirmLabel: trans('integrations.revoke'),
    });

    if (!confirmed) {
        return;
    }

    router.delete(route('settings.api-tokens.destroy', { token: token.id }), { preserveScroll: true });
}

function abilityLabel(abilities: TokenAbility[]): string {
    return abilities.includes('write') ? trans('integrations.read_and_write') : trans('integrations.read_only');
}
</script>

<template>
    <AppLayout>
        <Head :title="trans('common.api')" />

        <SettingsLayout>
            <div class="space-y-8">
                <HeadingSmall :title="trans('common.api')" :description="trans('integrations.access_tokens_for_your_own_scripts')" />

                <a
                    :href="props.docsUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="text-brand-soft inline-block text-base font-medium hover:underline"
                >
                    {{ trans('integrations.api_documentation') }}
                </a>

                <!-- The cursor goes to its field, which says what it is: it is shown only this once. -->
                <div v-if="props.createdToken" class="border-brand bg-surface rounded-xl border px-5 py-4">
                    <h3 class="text-ink text-base font-semibold">{{ trans('integrations.your_new_token') }}</h3>
                    <p class="text-ink-muted mt-0.5 mb-3 text-sm">
                        {{ trans('integrations.copy_it_now_this_is_the') }}
                    </p>
                    <CopyField
                        id="created-token"
                        takes-cursor
                        :value="props.createdToken"
                        :label="trans('integrations.your_new_token')"
                        :failure="trans('integrations.could_not_copy_the_token')"
                    />
                </div>

                <form @submit.prevent="create">
                    <SavingFieldset :processing="form.processing" class="min-w-0">
                        <SettingsCard
                            :title="trans('integrations.new_token')"
                            :description="trans('integrations.a_token_reads_your_library_through')"
                        >
                            <SettingsRow :title="trans('common.name')" for="token-name" :error="form.errors.name">
                                <input
                                    id="token-name"
                                    v-model="form.name"
                                    type="text"
                                    :maxlength="props.nameMax"
                                    :placeholder="trans('integrations.laptop_script')"
                                    :class="[SETTINGS_FIELD_CLASS, 'block w-full']"
                                />
                            </SettingsRow>
                            <SettingsRow :title="trans('integrations.expires_on_optional')" for="token-expires" :error="form.errors.expires_at">
                                <input id="token-expires" v-model="form.expires_at" type="date" :class="[SETTINGS_FIELD_CLASS, 'block w-full']" />
                            </SettingsRow>
                            <SettingsRow :title="trans('integrations.allow_writing')" layout="inline" :error="form.errors.write">
                                <template #description>
                                    <p id="token-write-help" class="text-ink-muted mt-0.5 text-sm">
                                        {{ trans('integrations.marking_watched_rating_statuses_progress_favorites') }}
                                    </p>
                                </template>
                                <ToggleSwitch v-model="form.write" :label="trans('integrations.allow_writing')" described-by="token-write-help" />
                            </SettingsRow>
                            <div class="pt-5">
                                <Button type="submit" size="sm" :busy="form.processing">{{ trans('integrations.create_token') }}</Button>
                            </div>
                        </SettingsCard>
                    </SavingFieldset>
                </form>

                <SettingsCard :title="trans('integrations.your_tokens')">
                    <p v-if="props.tokens.length === 0" class="text-ink-muted text-sm">
                        {{ trans('integrations.no_tokens_yet_create_one_to') }}
                    </p>

                    <ul v-else class="divide-line-subtle divide-y">
                        <li
                            v-for="token in props.tokens"
                            :key="token.id"
                            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-3 first:pt-0 last:pb-0"
                        >
                            <div class="min-w-0">
                                <div class="text-ink text-sm font-medium">{{ token.name }}</div>
                                <MetaLine
                                    class="text-ink-muted mt-0.5 text-sm"
                                    :parts="[
                                        abilityLabel(token.abilities),
                                        token.lastUsedAt
                                            ? trans('integrations.last_used_time', { time: relativeTime(token.lastUsedAt) ?? '' })
                                            : trans('integrations.never_used'),
                                        token.expiresAt
                                            ? trans('integrations.expires_date', { date: formatDateTime(token.expiresAt) ?? '' })
                                            : undefined,
                                    ]"
                                />
                            </div>
                            <button
                                type="button"
                                :aria-label="trans('integrations.revoke_token', { name: token.name })"
                                class="text-danger shrink-0 text-sm font-medium hover:underline"
                                @click="revoke(token)"
                            >
                                {{ trans('integrations.revoke') }}
                            </button>
                        </li>
                    </ul>
                </SettingsCard>

                <SettingsCard
                    v-if="props.mcpUrl"
                    :title="trans('integrations.ai_assistant_mcp')"
                    :description="trans('integrations.connect_an_ai_assistant_with_one')"
                >
                    <div>
                        <CopyField
                            id="mcp-url"
                            :value="props.mcpUrl"
                            :label="trans('integrations.mcp_server_address')"
                            :failure="trans('common.could_not_copy_the_link')"
                        />
                        <a
                            :href="`${props.docsUrl}#mcp-server-for-ai-assistants`"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="text-brand-soft mt-3 inline-block text-sm font-medium hover:underline"
                        >
                            {{ trans('integrations.how_to_connect_an_assistant') }}
                        </a>
                    </div>
                </SettingsCard>

                <p class="text-ink-muted text-sm">
                    {{ trans('integrations.send_the_token_as_an_authorization') }}
                    <code class="text-ink-secondary font-mono">Authorization: Bearer &lt;token&gt;</code>
                </p>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
