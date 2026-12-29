import PhotosSection from '@/components/media/PhotosSection.vue';
import ComicCharacterPage from '@/pages/media/ComicCharacterPage.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { screen } from '@/test/dom';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import { appLayoutStub } from '@/test/stubs';
import type { ComicCharacter, MediaSummary } from '@/types/generated';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';

function render(changes: Partial<ComicCharacter> = {}, cards: Record<string, MediaSummary> = {}) {
    const character: ComicCharacter = {
        ref: '7',
        name: 'Echo',
        portrait: null,
        summary: null,
        realName: null,
        birth: null,
        publisher: null,
        origin: null,
        aliases: [],
        creators: [],
        powers: [],
        sections: {},
        illustrations: {},
        photos: [],
        debut: null,
        series: [],
        appearances: [],
        total: 0,
        page: 1,
        pages: 1,
        friends: [],
        enemies: [],
        teams: [],
        movies: [],
        arcs: [],
        externalLinks: {},
        ...changes,
    };
    return mount(ComicCharacterPage, { props: { character, cards }, global: { stubs: { AppLayout: appLayoutStub } } });
}

it('leaves absent facts, galleries and sections off the profile', () => {
    const wrapper = render();
    expect(wrapper.get('h1').text()).toBe('Echo');
    expect(wrapper.find('img,dl,details,section,button').exists()).toBe(false);
});

it('links the biography, series, appearances and related characters without looking any of them up', { timeout: AXE_TIMEOUT }, async () => {
    const visit = vi.spyOn(router, 'get').mockImplementation(() => undefined);
    const entry = { name: 'Opening', ref: '4', url: null };
    const wrapper = render({
        realName: 'Fox',
        summary: 'An introduction.',
        portrait: 'https://example.test/a.jpg',
        photos: ['https://example.test/b.jpg'],
        debut: entry,
        creators: ['A', 'B'],
        powers: ['Flight', 'Speed'],
        teams: ['Team', 'A', 'B', 'C', 'Last team'],
        movies: ['Film'],
        arcs: ['Story'],
        series: [entry, { ...entry, name: 'Untitled', ref: null }],
        friends: Array.from({ length: 15 }, (_, i) => ({ ...entry, ref: String(20 + i), name: 'Friend ' + i })),
        enemies: [entry],
        appearances: [{ ...entry, ref: '5', name: '' }],
        total: 21,
        pages: 2,
        sections: { Origin: [{ text: 'A friend', characterRef: '9', issueId: null, comicRef: null, heading: null }] },
    });
    expect(wrapper.get('img').attributes('alt')).toBe('Echo');
    expect(wrapper.getComponent(PhotosSection).props('posters')).toHaveLength(1);
    expect(wrapper.get('dl').text()).toContain('Flight, Speed');
    const teams = wrapper.get('dl button');
    expect(wrapper.text()).not.toContain('Last team');
    await teams.trigger('click');
    expect(wrapper.get('dl').text()).toContain('Team, A, B, C, Last team');
    await teams.trigger('click');
    expect(wrapper.text()).not.toContain('Last team');
    expect(wrapper.find('a[href="/title.details/comic/4"]').exists()).toBe(false);
    expect(wrapper.get('a[href="/issue.link/5"]').text()).toBe('Untitled issue (ID 5)');
    expect(wrapper.text()).not.toContain('Friend 14');
    expect(wrapper.get('a[href="/characters.details/20"]').text()).toBe('Friend 0');
    await wrapper.get('nav[aria-label="Allies"]').get('button[aria-label="Next"]').trigger('click');
    expect(wrapper.text()).toContain('Friend 14');
    expect(visit).not.toHaveBeenCalled();
    await expectAccessible(wrapper);
    expect(wrapper.text()).not.toContain('death');
    await wrapper.get('nav[aria-label="Pagination"] button[aria-label="Next"]').trigger('click');
    expect(visit).toHaveBeenCalledWith('/characters.details/7', { page: 2 }, expect.objectContaining({ preserveState: true, preserveScroll: true }));
});

it('shows all appearances and sorts the displayed page without a new visit', async () => {
    useMediaTypes();
    const visit = vi.spyOn(router, 'get').mockImplementation(() => undefined);
    const appearances = Array.from({ length: 20 }, (_, i) => ({ name: 'Story ' + i, ref: String(20 - i), url: null }));
    const cards = Object.fromEntries(
        appearances.map(({ ref }) => [
            'issue:' + ref,
            mediaSummary({
                type: 'issue',
                ref: '42:' + ref,
                title: 'Series ' + ref,
                releaseDate: '2025-01-' + ref.padStart(2, '0'),
                extra: { issueNumber: ref },
            }),
        ]),
    );
    const wrapper = render({ appearances, total: 20 }, cards);
    expect(wrapper.get('section[data-results]').text()).not.toContain('more');
    expect(wrapper.findAll('[data-card]')).toHaveLength(20);
    await wrapper.get('select').setValue('title');
    expect(wrapper.get('[data-card]').text()).toContain('Series 1');
    await wrapper.get('select').setValue('release');
    expect(wrapper.get('[data-card]').text()).toContain('Series 20');
    expect(visit).not.toHaveBeenCalled();
});

it('uses one local search across both groups and resets the page when filtering', async () => {
    const visit = vi.spyOn(router, 'get').mockImplementation(() => undefined);
    const wrapper = render({
        friends: Array.from({ length: 15 }, (_, i) => ({ ref: String(i + 1), name: 'Ally ' + i, url: null })),
        enemies: [{ ref: '40', name: 'Enemy 14', url: null }],
    });
    const search = wrapper.get('input[type="search"]');
    expect(wrapper.findAll('input[type="search"]')).toHaveLength(1);
    await wrapper.get('button[aria-label="Next"]').trigger('click');
    vi.useFakeTimers();
    try {
        await search.setValue('14');
        await vi.advanceTimersByTimeAsync(150);
        expect(wrapper.get('ul a').text()).toBe('Ally 14');
        await wrapper.get('button[aria-pressed="false"]').trigger('click');
        expect(wrapper.get('ul a').text()).toBe('Enemy 14');
        expect(wrapper.find('nav').exists()).toBe(false);
        await search.setValue('nobody');
        await vi.advanceTimersByTimeAsync(150);
        expect(wrapper.get('[role="status"]').text()).toContain('nobody');
        expect(visit).not.toHaveBeenCalled();
    } finally {
        vi.useRealTimers();
    }
});

it('shows a single group without a redundant selector', () => {
    const wrapper = render({ enemies: [{ ref: '40', name: 'Foe', url: null }] });
    expect(wrapper.get('h2').text()).toBe('Enemies');
    expect(wrapper.get('ul a').text()).toBe('Foe');
    expect(wrapper.find('ul a svg').exists()).toBe(false);
    expect(wrapper.find('input,button[aria-pressed]').exists()).toBe(false);
});

it.each([null, 'May 1992'])('keeps aliases last and movies inside details with birth %s', async (birth) => {
    const wrapper = render({
        realName: 'Alex River',
        publisher: 'Star Press',
        birth,
        origin: 'Human',
        aliases: ['Echo II', 'Scout'],
        creators: ['Smith'],
        movies: ['One', 'Two'],
    });
    try {
        expect(wrapper.findAll('dl dt').at(-1)?.text()).toBe('Also known as');
        expect(wrapper.findAll('dl dd').at(-1)?.text()).toBe('Echo II, Scout');
        expect(wrapper.get('dl').text()).not.toContain('Movies');
        await wrapper.get('button[aria-label="Details"]').trigger('click');
        await flushPromises();
        const dialog = screen().get('[role="dialog"]');
        expect(dialog.findAll('li').map((item) => item.text())).toEqual(['One', 'Two']);
        expect(dialog.text()).not.toMatch(/Scout|Human|Smith|Born|May 1992/);
        expect(dialog.text()).toContain('Alex River');
        expect(dialog.text()).toContain('Star Press');
        expect(wrapper.findAll('dl dt').map((item) => item.text())).toEqual([
            'Real name',
            ...(birth ? ['Born'] : []),
            'Publisher',
            'Origin',
            'Creators',
            'Also known as',
        ]);
        if (birth) expect(wrapper.findAll('dl dd')[1]?.text()).toBe(birth);
    } finally {
        wrapper.unmount();
    }
});

it('does not open a second copy of the sidebar when no details remain', () => {
    const wrapper = render({ birth: '1992', aliases: ['Echo II'] });
    expect(wrapper.find('button[aria-label="Details"]').exists()).toBe(false);
});

it('keeps the same identity fields in details even without movie credits', async () => {
    const wrapper = render({ realName: 'River', publisher: 'Star Press' });
    try {
        await wrapper.get('button[aria-label="Details"]').trigger('click');
        await flushPromises();
        const dialog = screen().get('[role="dialog"]');
        expect(dialog.text()).toContain('River');
        expect(dialog.text()).toContain('Star Press');
        expect(dialog.text()).not.toContain('Movies');
    } finally {
        wrapper.unmount();
    }
});

it('keeps linked and unlinked series in details even without films or other metadata', async () => {
    const wrapper = render({
        series: [
            { name: 'Opening', ref: '4', url: null },
            { name: 'Second', ref: null, url: null },
        ],
    });
    try {
        expect(wrapper.find('dl').exists()).toBe(false);
        await wrapper.get('button[aria-label="Details"]').trigger('click');
        await flushPromises();
        const dialog = screen().get('[role="dialog"]');
        expect(dialog.get('a[href="/title.details/comic/4"]').text()).toBe('Opening');
        expect(dialog.text()).toContain('Opening, Second');
        expect(dialog.findAll('a')).toHaveLength(1);
    } finally {
        wrapper.unmount();
    }
});
