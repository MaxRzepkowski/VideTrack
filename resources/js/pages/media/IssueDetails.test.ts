import ComicIssues from '@/components/media/ComicIssues.vue';
import DetailsModal from '@/components/media/DetailsModal.vue';
import MediaHero from '@/components/media/MediaHero.vue';
import MediaStatusPanel from '@/components/media/MediaStatusPanel.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import PhotosSection from '@/components/media/PhotosSection.vue';
import { startPage } from '@/lib/pageFocus';
import { mediaUrl } from '@/lib/urls';
import IssueDetails from '@/pages/media/IssueDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mediaDetails, mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { setPageProps } from '@/test/page';
import { titlePageStubs } from '@/test/stubs';
import type { IssueCredits } from '@/types/generated';
import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

const comic = mediaSummary({ type: 'comic', ref: '42', title: 'Signal', year: 1993, progressTotal: 716, extra: { publisher: 'Press' } });
const person = { name: 'Echo', ref: '12', url: 'https://example.test/echo' };
const issue = mediaDetails<{ credits: IssueCredits }>({
    type: 'issue',
    ref: '42:123',
    title: 'Noise',
    year: 1993,
    releaseDate: '1993-08-19',
    extra: {
        credits: {
            issueNumber: '500',
            saleDate: '1993-08-19',
            coverDate: '1993-10-31',
            roles: { writer: [person], penciler: [person], artist: [person] },
            characters: [person, { ...person, name: 'Fox', ref: null, url: null }],
            arcs: [],
            objects: [],
            locations: [],
            teams: [],
            concepts: [],
        },
    },
});
beforeEach(() => useMediaTypes());

function photoProbe() {
    const image = document.createElement('img');
    vi.spyOn(window, 'Image').mockImplementation(function () {
        return image;
    });
    return {
        image,
        async load(width: number, height: number) {
            Object.defineProperties(image, {
                naturalWidth: { configurable: true, value: width },
                naturalHeight: { configurable: true, value: height },
            });
            image.dispatchEvent(new Event('load'));
            await nextTick();
        },
    };
}

describe('Issue details', () => {
    it.each([true, false])('keeps local issue actions and the series link when the source is missing (removed: %s)', (removedAtSource) => {
        const stored = { ...issue, extra: { issueNumber: '0' }, number: 501 };
        const wrapper = mount(IssueDetails, {
            props: { comic: { ...comic, extra: {} }, issue: stored, previous: null, next: null, fromLibrary: true, removedAtSource },
            global: { stubs: titlePageStubs },
        });
        expect(wrapper.get('[role="status"]').text()).toContain(removedAtSource ? 'no longer available' : 'provider is unavailable');
        const header = wrapper.getComponent(MediaTitleHeader);
        expect(header.props('chips')).toEqual(['#0']);
        expect(header.props('parentLink')?.href).toBe(mediaUrl(comic) + '?part=123');
        expect(wrapper.text()).toContain('Mark as read');
        expect(wrapper.text()).not.toContain('undefined');
    });
    it('keeps the month on the cover separate from the sale day and returns to this issue', { timeout: AXE_TIMEOUT }, async () => {
        const entry = { id: '124', number: '501', title: 'Next', offset: 0, releaseDate: null, posterPath: null, saleDate: null, coverDate: null };
        const wrapper = mount(IssueDetails, { props: { comic, issue, previous: null, next: entry }, global: { stubs: titlePageStubs } });
        const header = wrapper.getComponent(MediaTitleHeader);
        expect(header.props('chips')).toEqual(['#500', 'Press', 'August 19, 1993']);
        expect(header.props('detailRows')).toContainEqual({ label: 'Cover date', value: 'October 1993' });
        expect(header.props('parentLink')?.href).toBe(mediaUrl(comic) + '?part=123');
        expect(header.getComponent(DetailsModal).props('refresh')).toEqual({ url: '/media.refresh', data: { type: 'issue', ref: '42:123' } });
        expect(wrapper.get('a[href="/characters.details/12"]').text()).toBe('Echo');
        expect(wrapper.text()).toContain('Fox');
        expect(wrapper.find('.cast-scroll').exists()).toBe(false);
        await expectAccessible(wrapper);
    });
    it('links portraits to local profiles and keeps every credit when images fail', { timeout: AXE_TIMEOUT }, async () => {
        const characters = [
            person,
            { ...person, name: 'Fox', ref: null },
            { ...person, name: 'Wave', ref: '14' },
            { ...person, name: 'Shadow', ref: null, url: null },
        ];
        const wrapper = mount(IssueDetails, {
            props: {
                comic,
                issue: { ...issue, extra: { credits: { ...issue.extra.credits, characters } } },
                characterPortraits: {
                    '14': { url: 'https://example.test/14.jpg', appearances: 120 },
                    '12': { url: 'https://example.test/12.jpg', appearances: 9 },
                },
                previous: null,
                next: null,
            },
            global: { stubs: titlePageStubs },
        });
        const strip = wrapper.get('.cast-scroll');
        expect(strip.findAll('a').map((link) => link.text())).toEqual(['Wave', 'Echo', 'Fox']);
        expect(strip.get('a[href="/characters.details/12"] img').attributes('src')).toBe('https://example.test/12.jpg');
        expect(strip.get('a[href="https://example.test/echo"]').attributes('rel')).toBe('noopener noreferrer');
        expect(strip.text()).toContain('Shadow');
        await expectAccessible(wrapper);
        await strip.get('img').trigger('error');
        expect(strip.findAll('img')).toHaveLength(1);
        await strip.get('img').trigger('error');
        expect(wrapper.find('.cast-scroll').exists()).toBe(false);
        expect(wrapper.get('a[href="/characters.details/14"]').text()).toBe('Wave');
    });
    it('breaks appearance ties by name and keeps zero ahead of unknown counts even without photos', () => {
        const characters = ['Wave', 'Ash', 'Echo', 'Zen', 'Air'].map((name, i) => ({ name, ref: String(i + 1), url: null }));
        const wrapper = mount(IssueDetails, {
            props: {
                comic,
                issue: { ...issue, extra: { credits: { ...issue.extra.credits, characters } } },
                characterPortraits: {
                    '1': { url: null, appearances: 12 },
                    '2': { url: null, appearances: null },
                    '3': { url: null, appearances: 12 },
                    '4': { url: null, appearances: 0 },
                },
                previous: null,
                next: null,
            },
            global: { stubs: titlePageStubs },
        });
        expect(wrapper.findAll('a[href^="/characters.details/"]').map((link) => link.text())).toEqual(['Echo', 'Wave', 'Zen', 'Air', 'Ash']);
        expect(characters[0]?.name).toBe('Wave');
    });
    it('falls back to the cover month when no sale date is known', () => {
        const wrapper = mount(IssueDetails, {
            props: {
                comic,
                issue: { ...issue, releaseDate: '1993-10-31', extra: { credits: { ...issue.extra.credits, saleDate: null } } },
                previous: null,
                next: null,
            },
            global: { stubs: titlePageStubs },
        });
        expect(wrapper.getComponent(MediaTitleHeader).props('chips')).toContain('October 1993');
    });
    it('shows the progress in the status panel only', () => {
        setPageProps({ userLists: [], userStates: { 'comic:42': userState({ watchedEpisodes: 3, airedEpisodes: 716 }) } });
        const panel = mount(MediaStatusPanel, { props: { media: comic } });
        expect(panel.text()).toContain('Read 3 of 716 issues');
    });
    it('keeps the printed suffix on a result without a cover and offers keyboard navigation', { timeout: AXE_TIMEOUT }, async () => {
        const result = { ...issue, extra: { issueNumber: '616a', coverDate: null } };
        const issues = {
            cards: [
                { ...issue, extra: { issueNumber: '500', coverDate: '1993-10-31' } },
                { ...result, ref: '42:222' },
            ],
            pages: 36,
            page: 26,
            selected: null,
            missing: false,
        };
        const wrapper = mount(ComicIssues, { props: { comic, issues } });
        expect(wrapper.text()).toContain('#616a');
        expect(wrapper.text()).toContain('October 1993');
        expect(wrapper.text()).not.toContain('August');
        expect(wrapper.get('input').attributes('type')).not.toBe('number');
        expect(wrapper.get('input').attributes('maxlength')).toBe('100');
        await expectAccessible(wrapper);
    });

    it('uses the first wide illustration and keeps the entire gallery and issue controls', async () => {
        const probe = photoProbe();
        const image = 'https://example.test/illustration.jpg';
        const backdrops = ['https://example.test/portrait.jpg', image, 'https://example.test/another.jpg'];
        const credits = {
            ...issue.extra.credits,
            roles: {
                inker: [person],
                colorist: [person],
                letterer: [person],
                cover: [person],
                editor: [person],
                assistant: [person],
                creator: [person],
            },
            characters: [],
            arcs: [person],
            objects: [person],
            teams: [person],
            concepts: [person],
            locations: [person],
        };
        const previous = { id: '111', number: '0', title: 'Zero', offset: 1, releaseDate: null, posterPath: null, saleDate: null, coverDate: null };
        const wrapper = mount(IssueDetails, {
            props: { comic: { ...comic, year: null, extra: {} }, issue: { ...issue, extra: { credits }, backdrops }, previous, next: null },
            global: { stubs: titlePageStubs },
        });
        const hero = wrapper.getComponent(MediaHero);
        expect(hero.props('backdropPath')).toBeNull();
        expect(probe.image.src).toBe(backdrops[0]);
        await probe.load(1600, 2400);
        expect(hero.props('backdropPath')).toBeNull();
        expect(probe.image.src).toBe(image);
        await probe.load(1700, 1000);
        expect(hero.props('backdropPath')).toBe(image);
        expect(probe.image.src).toBe(image);
        expect(wrapper.getComponent(PhotosSection).props('backdrops')).toEqual(backdrops);
        expect(wrapper.getComponent(PhotosSection).props('trigger')).toBe('previews');
        expect(wrapper.getComponent(MediaStatusPanel).props('media').ref).toBe(issue.ref);
        expect(wrapper.text()).toContain('Rate this issue');
        expect(wrapper.text()).toContain('Mark as read');
        expect(wrapper.getComponent(MediaTitleHeader).props('parentLink')?.label).toBe(comic.title);
    });
    it('leaves the plain header for broken, small or insufficiently wide photos, even with a cover', async () => {
        const probe = photoProbe();
        const backdrops = ['broken', 'small', 'square', 'narrow', 'strip'].map((name) => 'https://example.test/' + name);
        const wrapper = mount(IssueDetails, {
            props: { comic, issue: { ...issue, backdrops, posters: ['https://example.test/cover.jpg'] }, previous: null, next: null },
            global: { stubs: titlePageStubs },
        });
        probe.image.dispatchEvent(new Event('error'));
        expect(probe.image.src).toBe(backdrops[1]);
        await probe.load(1279, 640);
        await probe.load(1500, 1500);
        await probe.load(1699, 1000);
        expect(probe.image.src).toBe(backdrops[4]);
        await probe.load(1920, 160);
        expect(wrapper.getComponent(MediaHero).find('img').exists()).toBe(false);
    });
    it('clears a previous backdrop and ignores late image loads after navigation', async () => {
        const first = photoProbe();
        const wrapper = mount(IssueDetails, {
            props: { comic, issue: { ...issue, backdrops: ['https://example.test/first.jpg'] }, previous: null, next: null },
            global: { stubs: titlePageStubs },
        });
        await first.load(1280, 720);
        const hero = wrapper.getComponent(MediaHero);
        expect(hero.get('img').attributes('src')).toBe('https://example.test/first.jpg');
        const second = photoProbe();
        await wrapper.setProps({ issue: { ...issue, ref: '42:124', backdrops: ['https://example.test/slow.jpg'] } });
        expect(hero.props('backdropPath')).toBeNull();
        await wrapper.setProps({ issue: { ...issue, ref: '42:125', backdrops: [] } });
        await second.load(1920, 1080);
        expect(hero.props('backdropPath')).toBeNull();
    });
    it('visits the requested range and focuses the selected issue only when it is present', async () => {
        const get = vi.spyOn(router, 'get').mockImplementation(() => undefined);
        const issues = {
            cards: [{ ...issue, extra: { issueNumber: '500', coverDate: '1993-10-31' } }],
            page: 1,
            pages: 36,
            selected: null,
            missing: false,
        };
        const wrapper = mount(ComicIssues, { attachTo: document.body, props: { comic, issues } });
        try {
            await wrapper.get('input').setValue(' 500 ');
            await wrapper.get('form').trigger('submit');
            expect(get).toHaveBeenCalledWith(
                mediaUrl(comic),
                { page: 1, number: '500' },
                expect.objectContaining({ only: ['issuePage', 'userStates', 'readingEntry', 'fromLibrary', 'removedAtSource'] }),
            );
            await wrapper.setProps({ issues: { ...issues, page: 26, selected: '42:123' } });
            expect(document.activeElement).toBe(wrapper.get('[data-issue] a').element);
            await wrapper.setProps({ issues: { ...issues, missing: true } });
            expect(wrapper.get('[role="status"]').text()).toContain('No issue');
            await wrapper.setProps({ issues: { ...issues, page: 2 } });
            await wrapper.get('nav button').trigger('click');
            expect(get).toHaveBeenLastCalledWith(mediaUrl(comic), { page: 1 }, expect.anything());
        } finally {
            get.mockRestore();
            wrapper.unmount();
        }
    });
});

it('returns from an issue to its cover after the page scroll reset and keeps keyboard focus there', () => {
    vi.useFakeTimers({ toFake: ['requestAnimationFrame'] });
    const main = document.createElement('main');
    main.id = 'content';
    main.tabIndex = -1;
    document.body.appendChild(main);
    const issues = {
        cards: [{ ...issue, extra: { issueNumber: '500', coverDate: '1993-10-31' } }],
        page: 26,
        pages: 36,
        selected: issue.ref,
        missing: false,
    };
    const wrapper = mount(ComicIssues, { attachTo: main, props: { comic, issues } });
    try {
        const card = wrapper.get('[data-issue]');
        const scroll = vi.spyOn(card.element, 'scrollIntoView');
        // A visit puts the viewport back at the top after the component mounts.
        // The global focus handler runs on the first frame of the new page.
        main.focus();
        requestAnimationFrame(startPage);
        vi.advanceTimersToNextFrame();
        expect(scroll).toHaveBeenCalledWith({ block: 'center' });
        expect(document.activeElement).toBe(card.get('[data-card-link]').element);
    } finally {
        wrapper.unmount();
        main.remove();
        vi.useRealTimers();
    }
});
