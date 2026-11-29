import MediaHero from '@/components/media/MediaHero.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { screen } from '@/test/dom';
import { video } from '@/test/factories';
import type { VideoData } from '@/types/media';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';

let wrapper: VueWrapper | null = null;

// The trailer plays in a dialog rendered into the body, so each test takes its own away.
afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

const clip = (key: string, type: VideoData['type'], official: boolean): VideoData => video({ key, type, name: key, official });

function hero(props: { backdropPath?: string | null; videos?: VideoData[]; color?: string | null } = {}): VueWrapper {
    wrapper?.unmount();
    wrapper = mount(MediaHero, { props: { backdropPath: null, ...props }, attachTo: document.body });

    return wrapper;
}

async function playTrailer(page: VueWrapper): Promise<string | undefined> {
    await page.find('button[aria-label="Play trailer"]').trigger('click');
    await flushPromises();

    return screen().find('iframe').attributes('src');
}

describe('MediaHero', () => {
    it('plays the official trailer before any other video', async () => {
        const src = await playTrailer(
            hero({ videos: [clip('clip', 'Clip', true), clip('fan-cut', 'Trailer', false), clip('official', 'Trailer', true)] }),
        );

        expect(src).toContain('official');
    });

    it('falls back to any trailer, then to any video', async () => {
        expect(await playTrailer(hero({ videos: [clip('clip', 'Clip', true), clip('fan-cut', 'Trailer', false)] }))).toContain('fan-cut');

        expect(await playTrailer(hero({ videos: [clip('clip', 'Clip', true)] }))).toContain('clip');
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const page = hero({ backdropPath: '/dune.jpg', videos: [clip('clip', 'Clip', true), clip('official', 'Trailer', true)] });

        await expectAccessible(page);

        await page.find('button[aria-label="Play trailer"]').trigger('click');
        await flushPromises();

        await expectAccessible(screen().get('[role="dialog"]'));
    });

    it('offers no play button without a video', () => {
        expect(hero().find('button[aria-label="Play trailer"]').exists()).toBe(false);
    });

    it("draws the backdrop, or fades a cover's colour into the page where there is none", () => {
        expect(hero({ backdropPath: '/dune.jpg' }).find('img').attributes('src')).toContain('/dune.jpg');

        expect(hero({ color: '#335577' }).find('[style*="linear-gradient"]').attributes('style')).toContain('#335577');
    });
});
