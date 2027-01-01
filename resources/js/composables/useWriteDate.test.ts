import { useWriteDate } from '@/composables/useWriteDate';
import type { WindowStep } from '@/lib/statusWindow';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { beforeEach, describe, expect, it } from 'vitest';
import { nextTick, ref } from 'vue';

beforeEach(() => useMediaTypes());

const play = { id: 7, watchedAt: '2016-01-01T12:00:41Z', outcome: 'completed' as const, amount: null, cycle: 1, source: null };

function dating() {
    const view = ref<WindowStep>({ name: 'main' });
    const date = useWriteDate(
        () => view.value,
        () => mediaSummary({ type: 'movie' }),
        () => userState(),
    );
    date.startFromNow();

    return { view, ...date };
}

describe('useWriteDate', () => {
    it('starts an entry being corrected from its own date, and leaves that date with the step', async () => {
        const { view, mode, customDate, pickedMoment } = dating();

        view.value = { name: 'edit', play };
        await nextTick();
        expect(mode.value).toBe('recorded');
        expect(customDate.value.local).toBe('2016-01-01T12:00');

        mode.value = 'custom';
        view.value = { name: 'add' };
        await nextTick();
        expect(mode.value).toBe('now');
        expect(pickedMoment.value).toBe('now');
    });

    it('starts an entry without a date from not knowing it', async () => {
        const { view, mode, recordedAt } = dating();

        view.value = { name: 'edit', play: { ...play, watchedAt: null } };
        await nextTick();

        expect(mode.value).toBe('unknown');
        expect(recordedAt.value).toBeNull();
    });

    it('keeps the day picked before a step that writes a new entry', async () => {
        const { view, mode } = dating();
        mode.value = 'release';

        view.value = { name: 'complete', newAttempt: true, note: '' };
        await nextTick();

        expect(mode.value).toBe('release');
    });
});
