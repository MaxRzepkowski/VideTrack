import { jsonFetch } from '@/lib/http';
import Tasks from '@/pages/settings/instance/Tasks.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed } from '@/test/dom';
import { taskRun } from '@/test/factories';
import { settingsPageStubs } from '@/test/stubs';
import type { ScheduleEntry, TaskRunItem } from '@/types/generated';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', async (actual) => ({ ...(await actual<typeof import('@/lib/http')>()), jsonFetch: vi.fn() }));
vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

const collections: ScheduleEntry = {
    name: 'refresh-collections',
    label: 'Refresh collections',
    frequency: 'tasks.weekly',
    nextRunAt: '2026-10-12T05:00:00+00:00',
    lastRunAt: '2026-10-05T05:00:00+00:00',
    lastStatus: 'failure',
    runningSince: null,
};

function page(runs: TaskRunItem[], schedule: ScheduleEntry[] = [], canClear = false) {
    return mount(Tasks, {
        props: { page: { runs, schedule, canClear } },
        global: {
            stubs: { ...settingsPageStubs },
        },
    });
}

describe('Tasks', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => {
        vi.useRealTimers();
        vi.mocked(jsonFetch).mockReset();
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        vi.mocked(jsonFetch).mockResolvedValue(new Response(JSON.stringify({ runs: [], schedule: [], canClear: true })));
        const wrapper = page(
            [
                taskRun({ id: 1, status: 'started', summary: 'Processing entry 2…', finishedAt: null }),
                taskRun({ id: 2, status: 'failure', summary: null, errors: ['A title was not found.'], details: ['Skipped 2 duplicates.'] }),
                taskRun({ id: 3 }),
            ],
            [
                collections,
                { ...collections, name: 'refresh-catalog', label: 'Refresh the catalog', frequency: 'tasks.every_3_hours', lastStatus: 'success' },
            ],
            true,
        );

        await buttonNamed(wrapper, 'Show 1 error').trigger('click');
        await buttonNamed(wrapper, 'Show 1 note').trigger('click');
        // axe waits on real timers; the poll the started run set up stays on the fake ones, never firing.
        vi.useRealTimers();

        await expectAccessible(wrapper);
    });

    it('names a run as the server does and says a success with errors finished with errors', () => {
        const wrapper = page([taskRun({ errors: ['A title was not found.'] })]);

        expect(wrapper.text()).toContain('Import from Trakt.tv');
        expect(wrapper.text()).toContain('Finished with errors');
    });

    it('asks for the runs again while one is under way, and shows what it gets', async () => {
        vi.mocked(jsonFetch).mockResolvedValue(
            new Response(JSON.stringify({ runs: [taskRun({ summary: 'Processed 9 entries.' })], schedule: [], canClear: true })),
        );
        const wrapper = page([taskRun({ status: 'started', summary: 'Processing entry 2…' })]);

        await vi.advanceTimersByTimeAsync(3000);
        await flushPromises();

        expect(jsonFetch).toHaveBeenCalledWith('/settings.tasks.page');
        expect(wrapper.text()).toContain('Processed 9 entries.');
        expect(wrapper.text()).toContain('Clear finished runs');
    });

    it('asks once at a time, and drops an answer the page has moved past', async () => {
        let answer: (response: Response) => void = () => undefined;
        vi.mocked(jsonFetch).mockImplementation(() => new Promise<Response>((resolve) => (answer = resolve)));
        const wrapper = page([taskRun({ status: 'started', summary: 'Processing entry 2…' })]);

        await vi.advanceTimersByTimeAsync(9000);
        expect(jsonFetch).toHaveBeenCalledTimes(1);

        // A visit (clearing, running a task) brings the page's own list first.
        await wrapper.setProps({ page: { runs: [taskRun({ status: 'started', summary: 'Queued again.' })], schedule: [], canClear: false } });
        answer(new Response(JSON.stringify({ runs: [taskRun({ summary: 'Stale.' })], schedule: [], canClear: true })));
        await flushPromises();

        expect(wrapper.text()).toContain('Queued again.');
        expect(wrapper.text()).not.toContain('Stale.');
    });

    it('lives through a poll that fails and asks again on the next tick', async () => {
        vi.mocked(jsonFetch).mockRejectedValueOnce(new TypeError('offline'));
        vi.mocked(jsonFetch).mockResolvedValue(
            new Response(JSON.stringify({ runs: [taskRun({ summary: 'Back.' })], schedule: [], canClear: false })),
        );
        const wrapper = page([taskRun({ status: 'started' })]);

        await vi.advanceTimersByTimeAsync(3000);
        await flushPromises();
        await vi.advanceTimersByTimeAsync(3000);
        await flushPromises();

        expect(wrapper.text()).toContain('Back.');
    });

    it('asks nothing while every run is over', async () => {
        page([taskRun()]);

        await vi.advanceTimersByTimeAsync(9000);

        expect(jsonFetch).not.toHaveBeenCalled();
    });

    it('lists the schedule with its last ending, and runs a task on demand once at a time', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);
        const wrapper = page([], [collections]);
        const button = wrapper.findAll('button').find((candidate) => candidate.text() === 'Run now');

        expect(wrapper.text()).toContain('Refresh collections');
        expect(wrapper.text()).toContain('Failed');

        await button?.trigger('click');
        await button?.trigger('click');

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith('/settings.tasks.run', { name: 'refresh-collections' }, expect.anything());
        expect(wrapper.text()).toContain('Running');
    });

    it('says since when a task runs, holds its button meanwhile, and gives it back once the run is over', async () => {
        const running = { ...collections, lastStatus: 'started' as const, runningSince: '2026-10-10T11:58:00+00:00' };
        vi.mocked(jsonFetch).mockResolvedValue(
            new Response(JSON.stringify({ runs: [], schedule: [{ ...running, lastStatus: 'success', runningSince: null }], canClear: false })),
        );
        const wrapper = page([], [running]);
        const button = () => wrapper.findAll('button').find((candidate) => ['Run now', 'Running…'].includes(candidate.text()));

        expect(wrapper.text()).toContain('Running since');
        expect(button()?.text()).toBe('Running…');
        expect(button()?.attributes('aria-busy')).toBe('true');

        await vi.advanceTimersByTimeAsync(3000);
        await flushPromises();

        expect(jsonFetch).toHaveBeenCalledWith('/settings.tasks.page');
        expect(wrapper.text()).not.toContain('Running since');
        expect(button()?.text()).toBe('Run now');
        expect(button()?.attributes('aria-busy')).toBeUndefined();
    });

    it('says a queued task waits, and holds its button until it is done', () => {
        const wrapper = page([], [{ ...collections, lastStatus: 'pending' }]);
        const button = wrapper.findAll('button').find((candidate) => candidate.text() === 'Running…');

        expect(wrapper.text()).toContain('Pending');
        expect(wrapper.text()).not.toContain('Running since');
        expect(button?.attributes('aria-busy')).toBe('true');
    });

    it("opens and closes a run's errors", async () => {
        const wrapper = page([taskRun({ errors: ['A title was not found.'] })]);
        const toggle = () => wrapper.findAll('button').find((candidate) => /errors?$/.test(candidate.text()));

        await toggle()?.trigger('click');
        expect(wrapper.text()).toContain('A title was not found.');

        await toggle()?.trigger('click');
        expect(wrapper.text()).not.toContain('A title was not found.');
    });

    it('clears the finished history once confirmed', async () => {
        const remove = vi.spyOn(router, 'delete').mockImplementation(() => undefined);

        await page([taskRun()], [], true)
            .findAll('button')
            .find((candidate) => candidate.text() === 'Clear finished runs')
            ?.trigger('click');
        await flushPromises();

        expect(remove).toHaveBeenCalledWith('/settings.tasks.destroy', expect.anything());
    });

    it('words every status a run or a scheduled task can end in', () => {
        const runs = (['pending', 'started', 'success', 'failure'] as const).map((status, index) => taskRun({ id: index, status }));
        const schedule = (['pending', 'started', 'success'] as const).map((lastStatus) => ({ ...collections, name: lastStatus, lastStatus }));
        const text = page(runs, schedule).text();

        for (const word of ['Pending', 'Started', 'Success', 'Failed']) {
            expect(text).toContain(word);
        }
    });

    it('keeps what it shows when the poll is not answered', async () => {
        vi.mocked(jsonFetch).mockResolvedValue(new Response(null, { status: 500 }));
        const wrapper = page([taskRun({ status: 'started', summary: 'Processing entry 2…' })]);

        await vi.advanceTimersByTimeAsync(3000);
        await flushPromises();

        expect(wrapper.text()).toContain('Processing entry 2…');
    });

    it('keeps what a run noted apart from its errors, and a success with notes a success', async () => {
        const wrapper = page([taskRun({ details: ['show:1 (Dark): no longer at the provider (kept as an archive entry).'] })]);
        const notes = () => wrapper.findAll('button').find((candidate) => /notes?$/.test(candidate.text()));

        expect(wrapper.text()).toContain('Success');
        expect(wrapper.text()).not.toContain('Finished with errors');
        expect(notes()?.text()).toBe('Show 1 note');

        await notes()?.trigger('click');
        expect(wrapper.text()).toContain('show:1 (Dark): no longer at the provider');
    });
});
