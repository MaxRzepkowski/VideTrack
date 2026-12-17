<script setup lang="ts">
import ConfirmAccountDialog from '@/components/ConfirmAccountDialog.vue';
import HeadingSmall from '@/components/HeadingSmall.vue';
import { Button } from '@/components/ui/button';
import { trans } from 'laravel-vue-i18n';
</script>

<template>
    <div class="space-y-6">
        <HeadingSmall :title="trans('settings.delete_account')" :description="trans('settings.delete_your_account_and_all_of')" />
        <div class="border-danger-line bg-danger-surface flex flex-col gap-4 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="text-danger relative min-w-0 space-y-0.5">
                <p class="font-medium">{{ trans('settings.warning') }}</p>
                <p class="text-sm">{{ trans('settings.please_proceed_with_caution_this_cannot') }}</p>
            </div>
            <ConfirmAccountDialog
                :title="trans('settings.are_you_sure_you_want_to_2')"
                :description="trans('settings.once_your_account_is_deleted_all')"
                :confirm-label="trans('settings.delete_account')"
                method="delete"
                :url="route('settings.profile.destroy')"
                id-prefix="delete-account"
                tone="destructive"
            >
                <Button variant="destructive" class="h-10 py-2">{{ trans('settings.delete_account') }}</Button>
            </ConfirmAccountDialog>
        </div>
    </div>
</template>
