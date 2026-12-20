import { jsonFetch } from '@/lib/http';
import Tasks from '@/pages/settings/Tasks.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed } from '@/test/dom';
import { taskRun } from '@/test/factories';
import { settingsPageStubs } from '@/test/stubs';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', async (actual) => ({ ...(await actual<typeof import('@/lib/http')>()), jsonFetch: vi.fn() }));
vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

describe('the tasks page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const wrapper = mount(Tasks, {
            props: {
                page: {
                    schedule: null,
                    runs: [
                        taskRun({ id: 1, status: 'failure', summary: null, errors: ['A title was not found.'], details: ['Skipped 2 duplicates.'] }),
                        taskRun({ id: 3 }),
                    ],
                    canClear: true,
                },
            },
            global: { stubs: settingsPageStubs },
        });

        await buttonNamed(wrapper, 'Show 1 error').trigger('click');
        await buttonNamed(wrapper, 'Show 1 note').trigger('click');

        await expectAccessible(wrapper);
    });

    it("asks for the user's runs again while an import is under way, and shows what it gets", async () => {
        vi.useFakeTimers();
        vi.mocked(jsonFetch).mockResolvedValue(
            new Response(JSON.stringify({ runs: [taskRun({ summary: 'Processed 9 entries.' })], canClear: true, schedule: null })),
        );
        const wrapper = mount(Tasks, {
            props: { page: { runs: [taskRun({ status: 'started', summary: 'Processing entry 2…' })], canClear: false, schedule: null } },
            global: { stubs: settingsPageStubs },
        });

        await vi.advanceTimersByTimeAsync(3000);
        await flushPromises();
        vi.useRealTimers();

        expect(jsonFetch).toHaveBeenCalledWith('/settings.tasks.page');
        expect(wrapper.text()).toContain('Processed 9 entries.');
        expect(wrapper.text()).toContain('Clear finished runs');
    });
});
