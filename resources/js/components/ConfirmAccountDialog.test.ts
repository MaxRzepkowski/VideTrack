import ConfirmAccountDialog from '@/components/ConfirmAccountDialog.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { screen } from '@/test/dom';
import type { VisitOptions } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { h } from 'vue';

let mounted: VueWrapper | null = null;

// The dialog renders into the body, so each test takes its own away.
afterEach(() => {
    mounted?.unmount();
    mounted = null;
});

async function openDialog() {
    mounted = mount(ConfirmAccountDialog, {
        props: {
            title: 'Clear everything?',
            description: 'All of it goes.',
            confirmLabel: 'Clear',
            method: 'delete',
            url: '/somewhere',
            idPrefix: 'clear',
            tone: 'destructive',
        },
        slots: { default: () => h('button', 'Open') },
        attachTo: document.body,
    });

    await mounted.get('button').trigger('click');
    await flushPromises();
}

async function type(value: string): Promise<void> {
    const field = document.body.querySelector<HTMLInputElement>('#clear-password')!;
    field.value = value;
    field.dispatchEvent(new Event('input'));
    await flushPromises();
}

function submit(): void {
    document.body.querySelector('[role="dialog"] form')!.dispatchEvent(new Event('submit'));
}

const dialog = () => document.body.querySelector('[role="dialog"]');

describe('the dialog confirming it is the viewer', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        await openDialog();

        await expectAccessible(screen().get('[role="dialog"]'));
    });

    it('is described by what it says is at stake', async () => {
        await openDialog();

        const id = dialog()?.getAttribute('aria-describedby');

        expect(id).toBeTruthy();
        expect(document.getElementById(id as string)?.textContent).toBe('All of it goes.');
    });

    it('sends the confirmation with the change, the way and to the address it is given', async () => {
        const visit = vi.spyOn(router, 'delete').mockImplementation(() => undefined as never);
        await openDialog();

        await type('secret');
        submit();

        expect(visit).toHaveBeenCalledWith('/somewhere', expect.objectContaining({ data: { password: 'secret', username: '' } }));
    });

    it('closes and says the change is done once the server takes it', async () => {
        vi.spyOn(router, 'delete').mockImplementation((_url, options?: VisitOptions) => {
            options?.onSuccess?.({} as never);

            return undefined as never;
        });
        await openDialog();

        submit();
        await flushPromises();

        expect(dialog()).toBeNull();
        expect(mounted!.emitted('done')).toHaveLength(1);
    });

    it('stays open and says nothing is done when the server refuses', async () => {
        vi.spyOn(router, 'delete').mockImplementation((_url, options?: VisitOptions) => {
            options?.onError?.({ password: 'The password is incorrect.' });

            return undefined as never;
        });
        await openDialog();

        submit();
        await flushPromises();

        expect(dialog()).not.toBeNull();
        expect(mounted!.emitted('done')).toBeUndefined();
    });

    it('forgets what was typed once closed', async () => {
        await openDialog();
        await type('secret');

        document.body.querySelector<HTMLButtonElement>('[role="dialog"] button[type="button"]')!.click();
        await flushPromises();
        await mounted!.get('button').trigger('click');
        await flushPromises();

        expect(document.body.querySelector<HTMLInputElement>('#clear-password')!.value).toBe('');
    });
});
