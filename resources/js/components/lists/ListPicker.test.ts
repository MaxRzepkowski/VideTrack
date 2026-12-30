import ListPicker from '@/components/lists/ListPicker.vue';
import type { UserList } from '@/types/media';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

const LISTS: UserList[] = [
    { id: 1, title: 'Backlog', systemKey: 'watchlist', itemCount: 12 },
    { id: 2, title: 'Crime classics', systemKey: null, itemCount: 1 },
];

const picker = (on: number[] = [], waiting = false) => mount(ListPicker, { props: { lists: LISTS, on, waiting } });

describe('ListPicker', () => {
    it('keeps focus on the same button through a pending tick and its result', async () => {
        const wrapper = mount(ListPicker, { attachTo: document.body, props: { lists: LISTS, on: [] } });
        const row = wrapper.get<HTMLButtonElement>('button[aria-pressed]');
        row.element.focus();
        await wrapper.setProps({ waiting: true });
        expect(document.activeElement).toBe(row.element);
        await wrapper.setProps({ waiting: false, on: [1] });
        expect(document.activeElement).toBe(row.element);
        expect(row.attributes('aria-pressed')).toBe('true');
        expect(row.classes()).toContain('focus-visible:-outline-offset-2');
        wrapper.unmount();
    });

    it('keeps the typed title without submitting it while waiting', async () => {
        const wrapper = picker([], true);
        await wrapper.get('input').setValue('Shortlist');
        await wrapper.get('form').trigger('submit');
        expect(wrapper.emitted('create')).toBeUndefined();
        await wrapper.setProps({ waiting: false });
        await wrapper.get('form').trigger('submit');
        expect(wrapper.emitted('create')).toEqual([['Shortlist']]);
    });

    it('ticks the lists the thing is on, each saying how much it holds', () => {
        const rows = picker([2]).findAll('button[aria-pressed]');

        expect(rows.map((row) => row.attributes('aria-pressed'))).toEqual(['false', 'true']);
        expect(rows[0]!.text()).toContain('12 items');
        expect(rows[1]!.text()).toContain('1 item');
    });

    it('asks for a tick to be written, and for a new list by its trimmed name, emptying the field', async () => {
        const wrapper = picker();

        await wrapper.findAll('button[aria-pressed]')[1]!.trigger('click');
        await wrapper.find('input').setValue('  Noir  ');
        await wrapper.find('form').trigger('submit');

        expect(wrapper.emitted('toggle')).toEqual([[LISTS[1]]]);
        expect(wrapper.emitted('create')).toEqual([['Noir']]);
        expect((wrapper.find('input').element as HTMLInputElement).value).toBe('');
    });

    it('makes nothing while the membership is not known yet', () => {
        expect(picker([], true).find('button[type="submit"]').attributes('disabled')).toBeDefined();
    });

    it('tells a screen reader the rows cannot be ticked yet, and lets them be once they can', () => {
        const waiting = picker([], true);

        expect(waiting.find('[aria-busy]').attributes('aria-busy')).toBe('true');
        expect(waiting.findAll('button[aria-pressed]').map((row) => row.attributes('aria-disabled'))).toEqual(['true', 'true']);

        const ready = picker();

        expect(ready.find('[aria-busy]').exists()).toBe(false);
        expect(ready.findAll('button[aria-pressed]').map((row) => row.attributes('aria-disabled'))).toEqual([undefined, undefined]);
    });

    it('asks for no tick while waiting, from the keyboard as from the pointer', async () => {
        const wrapper = picker([], true);

        await wrapper.findAll('button[aria-pressed]')[0]!.trigger('click');

        expect(wrapper.emitted('toggle')).toBeUndefined();
    });

    it('keeps the focus ring on a row instead of hiding it', () => {
        for (const row of picker().findAll('button[aria-pressed]')) {
            expect(row.classes()).not.toContain('focus-visible:outline-none');
        }
    });
});
