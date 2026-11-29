import Tasks from '@/pages/settings/Tasks.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed } from '@/test/dom';
import { taskRun } from '@/test/factories';
import { settingsPageStubs } from '@/test/stubs';
import { mount } from '@vue/test-utils';
import { describe, it, vi } from 'vitest';

vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

describe('the tasks page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const wrapper = mount(Tasks, {
            props: {
                runs: [
                    taskRun({ id: 1, status: 'failure', summary: null, errors: ['A title was not found.'], details: ['Skipped 2 duplicates.'] }),
                    taskRun({ id: 3 }),
                ],
                canClear: true,
            },
            global: { stubs: settingsPageStubs },
        });

        await buttonNamed(wrapper, 'Show 1 error').trigger('click');
        await buttonNamed(wrapper, 'Show 1 note').trigger('click');

        await expectAccessible(wrapper);
    });
});
