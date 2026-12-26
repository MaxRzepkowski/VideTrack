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

    it('keeps the lines of a longer value, to read and to copy', async () => {
        writeText.mockResolvedValue(undefined);
        const template = '{\n  "name": "{{Name}}"\n}';
        const wrapper = mount(CopyField, { props: { id: 'template', value: template, label: 'Paste the template' } });

        expect((wrapper.get('textarea').element as HTMLTextAreaElement).value).toBe(template);
        expect(wrapper.get('textarea').attributes('aria-label')).toBe('Paste the template');

        await wrapper.get('button').trigger('click');

        expect(writeText).toHaveBeenCalledWith(template);
    });

    it('leaves the cursor where it is unless asked to take it', () => {
        const wrapper = mount(CopyField, { props: { id: 'feed', value: ADDRESS }, attachTo: document.body });
        expect(document.activeElement).toBe(document.body);
        wrapper.unmount();

        const shownOnce = mount(CopyField, { props: { id: 'token', value: 'token-of-alex', takesCursor: true }, attachTo: document.body });
        expect(document.activeElement).toBe(shownOnce.get('input').element);
        shownOnce.unmount();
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
