<script setup lang="ts">
import ConfirmAccountField from '@/components/ConfirmAccountField.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref, useId } from 'vue';

/**
 * The dialog that asks the viewer to confirm it is them (ConfirmAccountField)
 * before a change that hands the account over or cannot be undone, then
 * sends the confirmation with the change. The trigger is the slot.
 */
const props = defineProps<{
    title: string;
    description: string;
    confirmLabel: string;
    method: 'post' | 'delete';
    url: string;
    idPrefix: string;
    /** What cannot be undone confirms with a red button. */
    tone: 'destructive' | 'default';
}>();

const emit = defineEmits<{ done: [] }>();

const confirmField = ref<InstanceType<typeof ConfirmAccountField> | null>(null);

const open = ref(false);

const form = useForm({
    password: '',
    username: '',
});

function onOpenChange(value: boolean): void {
    open.value = value;

    if (!value) {
        form.clearErrors();
        form.reset();
    }
}

function submit(event: Event): void {
    event.preventDefault();

    form.submit(props.method, props.url, {
        preserveScroll: true,
        onSuccess: () => {
            onOpenChange(false);
            emit('done');
        },
        onError: () => confirmField.value?.focus(),
        onFinish: () => form.reset(),
    });
}

const descriptionId = useId();
</script>

<template>
    <Dialog :open="open" @update:open="onOpenChange">
        <DialogTrigger as-child>
            <slot />
        </DialogTrigger>
        <!-- The window says what is at stake: the reader hears it with the title as the window opens. -->
        <DialogContent :aria-describedby="descriptionId">
            <form class="space-y-6" @submit="submit">
                <DialogHeader class="space-y-3">
                    <DialogTitle>{{ props.title }}</DialogTitle>
                    <DialogDescription :id="descriptionId">{{ props.description }}</DialogDescription>
                </DialogHeader>

                <ConfirmAccountField
                    ref="confirmField"
                    v-model:password="form.password"
                    v-model:username="form.username"
                    :errors="form.errors"
                    :id-prefix="props.idPrefix"
                />

                <DialogFooter>
                    <DialogClose as-child>
                        <Button type="button" variant="secondary" class="h-10 py-2">{{ trans('common.cancel') }}</Button>
                    </DialogClose>

                    <Button type="submit" :variant="props.tone" class="h-10 py-2" :disabled="form.processing">
                        {{ props.confirmLabel }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
