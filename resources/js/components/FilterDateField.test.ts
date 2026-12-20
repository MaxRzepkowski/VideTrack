import FilterDateField from '@/components/FilterDateField.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

function field(value: string | null = null) {
    const folds: Event[] = [];
    const wrapper = mount({
        components: { FilterDateField },
        template: '<div @change="fold"><FilterDateField label="From" :value="value" @commit="commits.push($event)" /></div>',
        data: () => ({ value, commits: [] as (string | null)[] }),
        methods: { fold: (event: Event) => folds.push(event) },
    });

    return { wrapper, folds, commits: () => (wrapper.vm as unknown as { commits: (string | null)[] }).commits };
}

describe('FilterDateField', () => {
    it('takes nothing while the date is typed, so the panel stays open', async () => {
        const { wrapper, folds, commits } = field();

        await wrapper.find('input').setValue('0002-01-15');

        expect(commits()).toEqual([]);
        expect(folds).toHaveLength(0);
    });

    it('takes a whole date picked or typed to the end, and folds the panel', async () => {
        const { wrapper, folds, commits } = field();

        await wrapper.find('input').setValue('2024-01-15');

        expect(commits()).toEqual(['2024-01-15']);
        expect(folds).toHaveLength(1);
    });

    it('takes the date on Enter, and leaving the field after it asks nothing more', async () => {
        const { wrapper, folds, commits } = field('2024-01-01');
        const input = wrapper.find('input');
        (input.element as HTMLInputElement).value = '2024-03-01';

        await input.trigger('keydown', { key: 'Enter' });
        await input.trigger('blur');

        expect(commits()).toEqual(['2024-03-01']);
        expect(folds).toHaveLength(1);
    });

    it('takes the date on leaving the field, leaving the panel open for the next one', async () => {
        const { wrapper, folds, commits } = field('2024-01-01');
        const input = wrapper.find('input');

        await input.trigger('blur');
        expect(commits()).toEqual([]);

        (input.element as HTMLInputElement).value = '2024-02-01';
        await input.trigger('blur');

        expect(commits()).toEqual(['2024-02-01']);
        expect(folds).toHaveLength(0);
    });
});
