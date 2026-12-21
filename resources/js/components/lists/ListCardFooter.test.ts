import ListCardFooter from '@/components/lists/ListCardFooter.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

const footer = (isPublic: boolean) => mount(ListCardFooter, { props: { title: 'Crime classics', itemCount: 3, isPublic } });

describe('ListCardFooter', () => {
    it('says in words whether others can see the list, not only by its icon', () => {
        expect(footer(true).find('.sr-only').text()).toBe('Public');
        expect(footer(false).find('.sr-only').text()).toBe('Private');
    });
});
