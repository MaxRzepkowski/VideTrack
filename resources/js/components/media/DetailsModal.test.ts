import DetailsModal from '@/components/media/DetailsModal.vue';
import RefreshButton from '@/components/media/RefreshButton.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { screen } from '@/test/dom';
import { nth } from '@/test/lists';
import type { CreatorLink, KeywordData } from '@/types/media';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';

let wrapper: VueWrapper | null = null;

// The dialog renders into the body, so each test takes its own away.
afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

type Props = InstanceType<typeof DetailsModal>['$props'];

const creator = (name: string, fields: Partial<CreatorLink> = {}): CreatorLink => ({
    name,
    kind: 'company',
    ref: null,
    provider: null,
    logoPath: null,
    ...fields,
});

/** The dialog, opened the way a user opens it: the "i" beside the title. */
async function opened(props: Partial<Props> = {}): Promise<VueWrapper> {
    wrapper = mount(DetailsModal, {
        props: { title: 'Details', rows: [], ...props },
        global: { stubs: { RefreshButton: { template: '<button type="button">Refresh</button>', emits: ['success'] } } },
        attachTo: document.body,
    });
    await wrapper.find('button[aria-label="Details"]').trigger('click');
    await flushPromises();

    return wrapper;
}

const links = () =>
    screen()
        .findAll('a')
        .map((link) => [link.text(), link.attributes('href')]);

describe('DetailsModal', () => {
    it('lists the rows that have something to say, and leaves out the empty ones', async () => {
        await opened({
            rows: [
                { label: 'Status', value: 'Ended' },
                { label: 'Budget', value: null },
                { label: 'Original title', value: '' },
            ],
        });

        expect(screen().text()).toContain('Status');
        expect(screen().text()).toContain('Ended');
        expect(screen().text()).not.toContain('Budget');
        expect(screen().text()).not.toContain('Original title');
    });

    it('turns a row of linked names into links, one after another', async () => {
        await opened({
            rows: [
                {
                    label: 'Platforms',
                    value: 'PC, Switch',
                    links: [
                        { name: 'PC', href: '/platforms/6' },
                        { name: 'Switch', href: '/platforms/130' },
                    ],
                },
            ],
        });

        expect(links()).toEqual([
            ['PC', '/platforms/6'],
            ['Switch', '/platforms/130'],
        ]);
        expect(screen().text()).toContain('PC, Switch');
    });

    it('links each creator the provider gave a page to, and names the others as they are', async () => {
        await opened({
            creatorRows: [
                { label: 'Developers', creators: [creator('CD Projekt Red', { ref: '908', provider: 'igdb' }), creator('Saber Interactive')] },
            ],
        });

        expect(links()).toEqual([['CD Projekt Red', '/company.details/igdb/908']]);
        expect(screen().text()).toContain('Saber Interactive');
    });

    it("shows a network's logo where it has one and its name where not, linking only those with a page", async () => {
        await opened({
            networks: [creator('HBO', { ref: '49', provider: 'tmdb', logoPath: '/hbo.png' }), creator('Local Access')],
        });

        expect(screen().find('img[alt="HBO"]').exists()).toBe(true);
        expect(screen().find('a[href="/network.details/tmdb/49"]').exists()).toBe(true);
        expect(screen().text()).toContain('Local Access');
        expect(links()).toHaveLength(1);
    });

    it('links studios to their company pages', async () => {
        await opened({ studios: [creator('A24', { ref: '41077', provider: 'tmdb' })] });

        expect(links()).toEqual([['A24', '/company.details/tmdb/41077']]);
    });

    it('shows the first keywords of a long list, each one leading to a discovery of titles like it', async () => {
        const keywords: KeywordData[] = Array.from({ length: 30 }, (_, index) => ({ ref: String(index + 1), name: `keyword ${index + 1}` }));

        await opened({ keywords, keywordType: 'movie' });

        const shown = links();

        // However many fit, they are the first ones, in order, and not all thirty.
        expect(shown.length).toBeGreaterThan(0);
        expect(shown.length).toBeLessThan(keywords.length);
        expect(shown.map(([name]) => name)).toEqual(keywords.slice(0, shown.length).map((keyword) => keyword.name));
        expect(nth(shown, 0)[1]).toContain('/discover');
    });

    it('names a keyword it cannot search by without a link', async () => {
        await opened({ keywords: [{ ref: null, name: 'heist' }], keywordType: 'movie' });

        expect(screen().text()).toContain('heist');
        expect(links()).toEqual([]);
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        wrapper = mount(DetailsModal, {
            props: {
                title: 'Details',
                rows: [
                    { label: 'Status', value: 'Ended' },
                    { label: 'Original title', value: 'Kimi no Na wa' },
                    {
                        label: 'Platforms',
                        value: 'PC, Switch',
                        links: [
                            { name: 'PC', href: '/platforms/6' },
                            { name: 'Switch', href: '/platforms/130' },
                        ],
                    },
                ],
                creatorRows: [
                    { label: 'Developers', creators: [creator('CD Projekt Red', { ref: '908', provider: 'igdb' }), creator('Saber Interactive')] },
                    { label: 'Publishers', creators: [creator('CD Projekt', { ref: '1', provider: 'igdb' })] },
                ],
                networks: [creator('HBO', { kind: 'network', ref: '49', provider: 'tmdb', logoPath: '/hbo.png' }), creator('Local Access')],
                studios: [creator('A24', { ref: '41077', provider: 'tmdb', logoPath: '/a24.png' }), creator('Plan B')],
                keywords: [
                    { ref: '9715', name: 'superhero' },
                    { ref: '1', name: 'heist' },
                    { ref: null, name: 'based on a novel' },
                ],
                keywordType: 'movie',
                links: {
                    imdb: 'https://www.imdb.com/title/tt0903747',
                    wikidata: 'https://www.wikidata.org/wiki/Q1079',
                    homepage: 'https://example.com',
                },
                refresh: { url: '/media/refresh', data: { type: 'movie', ref: '1' } },
            },
            attachTo: document.body,
        });

        await expectAccessible(wrapper);

        await wrapper.find('button[aria-label="Details"]').trigger('click');
        await flushPromises();

        await expectAccessible(screen().get('[role="dialog"]'));
    });

    it('closes once a refresh has gone through, the page reloading behind it', async () => {
        const modal = await opened({ refresh: { url: '/media/refresh', data: { type: 'movie', ref: '1' } } });

        modal.findComponent(RefreshButton).vm.$emit('success');
        await flushPromises();

        expect(screen().text()).not.toContain('Refresh');
    });
});
