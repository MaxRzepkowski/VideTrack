import PhotosSection from '@/components/media/PhotosSection.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, screen } from '@/test/dom';
import { nth } from '@/test/lists';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

beforeEach(() => {
    vi.stubGlobal(
        'Image',
        class {
            src = '';
        },
    );
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

function lightboxImages(): string[] {
    return [...document.querySelectorAll<HTMLImageElement>('[role="dialog"] img')].map((image) => image.getAttribute('src') ?? '');
}

describe('the photo lightbox', () => {
    it("opens on the tile's own size under the full image, and steps to the next photo", async () => {
        const wrapper = mount(PhotosSection, {
            props: { backdrops: ['/a.jpg', '/b.jpg'], posters: [] },
            attachTo: document.body,
        });

        await wrapper.findAll('button')[0]?.trigger('click');
        await flushPromises();

        expect(lightboxImages()).toEqual(['https://image.tmdb.org/t/p/w780/a.jpg', 'https://image.tmdb.org/t/p/original/a.jpg']);
        // Shown 1280 px wide, however large the original file.
        expect(document.querySelector('[role="dialog"] img:last-child')?.getAttribute('width')).toBe('1280');

        [...document.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')]
            .find((button) => button.getAttribute('aria-label') === 'Next photo')
            ?.click();
        await flushPromises();

        expect(lightboxImages()).toEqual(['https://image.tmdb.org/t/p/w780/b.jpg', 'https://image.tmdb.org/t/p/original/b.jpg']);

        wrapper.unmount();
    });

    describe('the previews', () => {
        const tiles = (backdrops: number, posters: number) =>
            mount(PhotosSection, {
                props: {
                    backdrops: Array.from({ length: backdrops }, (_, n) => `/b${n}.jpg`),
                    posters: Array.from({ length: posters }, (_, n) => `/p${n}.jpg`),
                },
            })
                .findAll('section > div > button')
                .map((tile) => (tile.find('img').exists() ? 'photo' : tile.text()));

        it('end on the "more" tile closing the row, not a tile left alone under it', () => {
            expect(tiles(4, 3)).toEqual(['photo', 'photo', 'photo', '+4']);
            expect(tiles(6, 0)).toEqual(['photo', 'photo', 'photo', 'photo', 'photo', 'photo']);
            expect(tiles(30, 10)).toEqual([...Array(7).fill('photo'), '+33']);
        });
    });
});

describe('the gallery', () => {
    let mounted: VueWrapper | null = null;

    afterEach(() => {
        mounted?.unmount();
        mounted = null;
    });

    const paths = (prefix: string, count: number) => Array.from({ length: count }, (_, n) => `/${prefix}${n}.jpg`);

    function section(props: { backdrops: string[]; posters: string[]; logos?: string[]; trigger?: 'previews' | 'link'; backdropsLabel?: string }) {
        mounted = mount(PhotosSection, { props, attachTo: document.body });

        return mounted;
    }

    const tabs = () =>
        screen()
            .findAll('button[aria-pressed]')
            .map((tab) => tab.text());
    const galleryImages = () =>
        screen()
            .findAll('[role="dialog"] img')
            .map((image) => image.attributes('src'));

    it('opens from the "more" tile on a tab for each kind it holds, each counting its images', async () => {
        await buttonNamed(section({ backdrops: paths('b', 4), posters: paths('p', 2) }), '+3').trigger('click');
        await flushPromises();

        expect(tabs()).toEqual(['Backdrops (4)', 'Posters (2)']);
        expect(galleryImages()).toHaveLength(4);

        await buttonNamed(screen(), 'Posters (2)').trigger('click');

        expect(galleryImages()).toEqual([expect.stringContaining('/p0.jpg'), expect.stringContaining('/p1.jpg')]);
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const wrapper = section({ backdrops: paths('b', 12), posters: paths('p', 8), logos: paths('l', 3) });

        await expectAccessible(wrapper);

        await buttonNamed(wrapper, '+16').trigger('click');
        await flushPromises();

        await expectAccessible(screen().get('[role="dialog"]'));

        await buttonNamed(screen(), 'Posters (8)').trigger('click');
        await nth(screen().findAll('[role="dialog"] button:not([aria-pressed])'), 0).trigger('click');
        await flushPromises();

        // The lightbox opens over the gallery, the second window in the document.
        await expectAccessible(nth(screen().findAll('[role="dialog"]'), 1));
    });

    it("calls an episode's stills photos", async () => {
        await buttonNamed(section({ backdrops: paths('s', 9), posters: [], backdropsLabel: 'Photos' }), '+2').trigger('click');
        await flushPromises();

        expect(tabs()).toEqual(['Photos (9)']);
    });

    it("opens from a quiet link on a person's page, without previews", async () => {
        const wrapper = section({ backdrops: [], posters: paths('p', 3), trigger: 'link' });

        expect(wrapper.find('img').exists()).toBe(false);

        await buttonNamed(wrapper, 'Photos').trigger('click');
        await flushPromises();

        expect(tabs()).toEqual(['Posters (3)']);
    });

    it('stays away with nothing to show', () => {
        expect(section({ backdrops: [], posters: [] }).find('section').exists()).toBe(false);
    });
});
