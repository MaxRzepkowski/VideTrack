import Api from '@/pages/settings/Api.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { settingsPageStubs } from '@/test/stubs';
import type { ApiTokenItem } from '@/types/generated';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

function token(overrides: Partial<ApiTokenItem> = {}): ApiTokenItem {
    return { id: 1, name: 'Laptop script', abilities: ['read'], lastUsedAt: null, createdAt: '2026-10-01T10:00:00Z', expiresAt: null, ...overrides };
}

function page(tokens: ApiTokenItem[] = [], createdToken: string | null = null, mcpUrl: string | null = 'https://tracker.example.com/api/mcp') {
    return mount(Api, {
        props: { tokens, createdToken, nameMax: 60, docsUrl: 'https://github.com/example/fork/blob/main/docs/api.md', mcpUrl },
        global: { stubs: { ...settingsPageStubs, Head: true } },
    });
}

describe('the API settings page', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const tokens = [
            token(),
            token({ id: 2, name: 'Sync job', abilities: ['read', 'write'], lastUsedAt: '2026-10-09T08:00:00Z', expiresAt: '2027-01-01T00:00:00Z' }),
        ];

        await expectAccessible(page(tokens, 'plain-token-shown-once'));
    });

    it('links the API reference kept with the source, in a new tab', () => {
        const link = page()
            .findAll('a')
            .find((anchor) => anchor.text() === 'API documentation');

        expect(link?.attributes('href')).toBe('https://github.com/example/fork/blob/main/docs/api.md');
        expect(link?.attributes('target')).toBe('_blank');
        expect(link?.attributes('rel')).toBe('noopener noreferrer');
    });

    it('makes a token with the name, the end and the writing chosen', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
        const wrapper = page();
        expect(wrapper.get('#token-name').attributes('maxlength')).toBe('60');

        const write = wrapper.get('input[role="switch"]');
        expect(wrapper.get(`#${write.attributes('aria-describedby')}`).text()).toContain('rating');

        await wrapper.get('#token-name').setValue('Laptop script');
        await wrapper.get('#token-expires').setValue('2027-01-01');
        await wrapper.get('input[role="switch"]').setValue(true);
        await wrapper.get('form').trigger('submit');

        expect(visit).toHaveBeenCalledWith(
            '/settings.api-tokens.store',
            expect.objectContaining({ method: 'post', data: { name: 'Laptop script', write: true, expires_at: '2027-01-01' } }),
        );
    });

    it('says under the field what is wrong with it', async () => {
        vi.spyOn(router, 'visit').mockImplementation(((_url: string, options: { onError?: (errors: Record<string, string>) => void }) =>
            options.onError?.({ name: 'The name is required.' })) as never);
        const wrapper = page();

        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(wrapper.get('#token-name-error').text()).toBe('The name is required.');
    });

    it('says there are no tokens yet', () => {
        expect(page().text()).toContain('No tokens yet.');
    });

    it('names what each token may do and whether it was ever used', () => {
        const text = page([token(), token({ id: 2, name: 'Sync job', abilities: ['read', 'write'] })]).text();

        expect(text).toContain('Laptop script');
        expect(text).toContain('Read only');
        expect(text).toContain('Read and write');
        expect(text).toContain('Never used');
    });

    it('heads each card and names each revoke button with its token', () => {
        const wrapper = page([token(), token({ id: 2, name: 'Sync job' })]);

        expect(wrapper.findAll('h3').map((heading) => heading.text())).toEqual(['New token', 'Your tokens', 'AI assistant (MCP)']);
        expect(wrapper.findAll('button[aria-label^="Revoke"]').map((button) => button.attributes('aria-label'))).toEqual([
            'Revoke: Laptop script',
            'Revoke: Sync job',
        ]);
    });

    it('shows a new token once, ready to copy, with the cursor in its field', () => {
        const wrapper = mount(Api, {
            props: {
                tokens: [],
                createdToken: 'plain-token-shown-once',
                nameMax: 60,
                docsUrl: 'https://github.com/example/fork/blob/main/docs/api.md',
                mcpUrl: null,
            },
            global: { stubs: { ...settingsPageStubs, Head: true } },
            attachTo: document.body,
        });
        const input = wrapper.find('#created-token');

        expect((input.element as HTMLInputElement).value).toBe('plain-token-shown-once');
        expect(document.activeElement).toBe(input.element);
        wrapper.unmount();
    });

    it('names where an AI assistant connects and links how', () => {
        const wrapper = page();
        const link = wrapper.findAll('a').find((anchor) => anchor.text() === 'How to connect it');

        expect((wrapper.find('#mcp-url').element as HTMLInputElement).value).toBe('https://tracker.example.com/api/mcp');
        expect(link?.attributes('href')).toBe('https://github.com/example/fork/blob/main/docs/api.md#mcp-server-for-ai-assistants');
    });

    it('says nothing of assistants when the instance closed the MCP server', () => {
        const wrapper = page([], null, null);

        expect(wrapper.find('#mcp-url').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('AI assistant');
    });
});
