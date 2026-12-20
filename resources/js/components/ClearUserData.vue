<script setup lang="ts">
import LiveMessage from '@/components/LiveMessage.vue';
import ConfirmAccountDialog from '@/components/ConfirmAccountDialog.vue';
import HeadingSmall from '@/components/HeadingSmall.vue';
import { Button } from '@/components/ui/button';
import { NOTICE_MS } from '@/lib/ui';
import { refAutoReset } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';

// Said for a moment under the button, as a saved form says it.
const cleared = refAutoReset(false, NOTICE_MS);
</script>

<template>
    <div class="space-y-6">
        <HeadingSmall :title="trans('settings.clear_all_data')" :description="trans('settings.remove_your_watch_history_ratings_favorites')" />
        <div class="border-danger-line bg-danger-surface flex flex-col gap-4 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="text-danger relative min-w-0 space-y-0.5">
                <p class="font-medium">{{ trans('settings.warning') }}</p>
                <p class="text-sm">{{ trans('settings.your_account_stays_but_all_tracked') }}</p>
            </div>
            <ConfirmAccountDialog
                :title="trans('settings.are_you_sure_you_want_to')"
                :description="trans('settings.your_entire_watch_history_ratings_favorites')"
                :confirm-label="trans('settings.clear_all_data')"
                method="delete"
                :url="route('settings.data.destroy')"
                id-prefix="clear-data"
                tone="destructive"
                @done="cleared = true"
            >
                <Button variant="destructive" class="h-10 py-2">{{ trans('settings.clear_all_data') }}</Button>
            </ConfirmAccountDialog>
        </div>
        <LiveMessage class="text-action-watched text-sm" :message="cleared ? trans('settings.all_data_cleared') : null" />
    </div>
</template>
