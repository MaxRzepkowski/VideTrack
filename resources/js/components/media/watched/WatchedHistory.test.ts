import WatchedHistory from '@/components/media/watched/WatchedHistory.vue';
import { answerConfirm } from '@/test/confirm';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import { reloadAtOnce, sent } from '@/test/http';
import type { MediaSummary, PlayEntry } from '@/types/media';
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

vi.mock('@/composables/useConfirm', () => import('@/test/confirm'));

beforeEach(() => {
    useMediaTypes();
    reloadAtOnce();
});

const game = mediaSummary({ type: 'game', ref: 'g1', title: 'Hades' });

function play(overrides: Partial<PlayEntry> = {}): PlayEntry {
    return { id: 7, watchedAt: '2026-10-01T20:00:00Z', outcome: 'completed', amount: 600, cycle: 1, source: null, ...overrides };
}

function history(plays: PlayEntry[], media: MediaSummary = game, withProgress = true) {
    return mount(WatchedHistory, { props: { media, plays, withProgress } });
}

describe('WatchedHistory', () => {
    it('says what each attempt was: dropped ones, a later cycle, the hours it took', () => {
        const list = history([play(), play({ id: 8, outcome: 'dropped', amount: null, cycle: 2 })]);

        expect(list.text()).toContain('10h');
        expect(list.text()).toContain('Dropped');
        expect(list.text()).toContain('Cycle 2');
        // Nothing recorded is a dash on screen, the sentence for a screen reader.
        expect(list.findAll('span[aria-hidden="true"]').map((dash) => dash.text())).toContain('–');
        expect(list.find('.sr-only').text()).toBe('No playtime recorded');
        expect(list.text()).not.toContain('Cycle 1');
    });

    it('corrects the hours of an attempt and tells the dialog to read the list again', async () => {
        const list = history([play()]);

        await list.find('[aria-label="Edit hours"]').trigger('click');
        await list.find('input[type="number"]').setValue('12');
        await list.find('input[type="number"]').trigger('keyup', { key: 'Enter' });
        await flushPromises();

        expect(sent).toEqual([{ url: '/ui.plays.update/7', method: 'PATCH', body: { amount: 720 } }]);
        expect(list.emitted('changed')).toHaveLength(1);
    });

    it.each([
        { media: game, amount: 90 },
        { media: game, amount: 2 },
        { media: mediaSummary({ type: 'book', progressTotal: 320 }), amount: 400 },
    ])('preserves $amount units on saving an untouched $media.type entry', async ({ media, amount }) => {
        const list = history([play({ amount })], media);

        await list.get('button').trigger('click');
        await list.get('[aria-label="Save"]').trigger('click');
        await flushPromises();

        expect(sent).toEqual([]);
        expect(list.emitted('changed')).toBeUndefined();
        expect(list.find('input').exists()).toBe(false);
    });

    it('leaves the original minutes alone when the user types the rounded hours back and presses Enter', async () => {
        const list = history([play({ amount: 61 })]);

        await list.get('[aria-label="Edit hours"]').trigger('click');
        const input = list.get('input');
        await input.setValue('2');
        await input.setValue('1');
        await input.trigger('keyup', { key: 'Enter' });
        await flushPromises();

        expect(sent).toEqual([]);
        expect(list.emitted('changed')).toBeUndefined();
        expect(list.find('input').exists()).toBe(false);
    });

    it('can clear a short play even when the previous entry had an empty field', async () => {
        const list = history([play({ amount: null }), play({ id: 8, amount: 2 })]);

        await list.get('button[aria-label="Edit hours"]').trigger('click');
        await list.get('button[aria-label="Edit hours"]').trigger('click');
        expect(list.get('input').element.value).toBe('0');
        await list.get('input').setValue('');
        await list.get('[aria-label="Save"]').trigger('click');
        await flushPromises();

        expect(sent).toEqual([{ url: '/ui.plays.update/8', method: 'PATCH', body: { amount: null } }]);
        expect(list.emitted('changed')).toHaveLength(1);
    });

    it('offers no correction where the title counts no progress', () => {
        expect(
            history([play({ amount: null })], mediaSummary({ type: 'movie' }), false)
                .find('[aria-label="Edit hours"]')
                .exists(),
        ).toBe(false);
    });

    it('keeps an attempt the user did not confirm removing', async () => {
        answerConfirm.mockResolvedValueOnce(false);
        const list = history([play(), play({ id: 8 })]);

        await list.find('[aria-label="Remove this play"]').trigger('click');
        await flushPromises();

        expect(sent).toEqual([]);
        expect(list.emitted('changed')).toBeUndefined();
    });

    it('says the history emptied once its last attempt goes, instead of only that it changed', async () => {
        const list = history([play()]);

        await list.find('[aria-label="Remove this play"]').trigger('click');
        await flushPromises();

        expect(sent).toEqual([{ url: '/ui.plays.destroy/7', method: 'DELETE', body: undefined }]);
        expect(list.emitted('emptied')).toHaveLength(1);
        expect(list.emitted('changed')).toBeUndefined();
    });
});
