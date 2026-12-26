import CopyField from '@/components/settings/CopyField.vue';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';

const writeText = vi.fn();

const ADDRESS = 'https://example.com/calendar/abc.ics';

const field = (props: { failure?: string } = {}) => mount(CopyField, { props: { id: 'feed', value: ADDRESS, ...props } });

beforeEach(() => vi.stubGlobal('navigator', { clipboard: { writeText } }));

afterEach(() => {
    vi.unstubAllGlobals();
    writeText.mockReset();
});

describe('CopyField', () => {
    it('copies the value and says so on its button', async () => {
        writeText.mockResolvedValue(undefined);
        const wrapper = field();
        expect(wrapper.get('button').text()).toBe('Copy');

        await wrapper.get('button').trigger('click');
        await flushPromises();

        expect(writeText).toHaveBeenCalledWith(ADDRESS);
        expect(wrapper.get('button').text()).toBe('Copied');
    });

    it('selects the whole value as the cursor enters, for a browser that denies the clipboard', async () => {
        const input = field().get('input');
        const select = vi.spyOn(input.element, 'select');

        await input.trigger('focus');

        expect(select).toHaveBeenCalledOnce();
    });

    it('says in the caller’s words that copying failed', async () => {
        writeText.mockRejectedValue(new Error('denied'));
        const error = vi.spyOn(toast, 'error').mockImplementation(() => 1);
        const wrapper = field({ failure: 'Could not copy the link.' });

        await wrapper.get('button').trigger('click');
        await flushPromises();

        expect(error).toHaveBeenCalledWith('Could not copy the link.');
        expect(wrapper.get('button').text()).toBe('Copy');
    });
});
