import SectionMoreLink from '@/components/SectionMoreLink.vue';
import UserProfile from '@/pages/users/UserProfile.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mediaSummary, profile, useMediaTypes } from '@/test/factories';
import { route } from '@/test/route';
import { appLayoutStub } from '@/test/stubs';
import { mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/composables/useReloadAfterWrites', () => ({ useReloadAfterWrites: vi.fn() }));

function page(isOwner: boolean) {
    return shallowMount(UserProfile, {
        props: {
            profile: profile({ memberSince: '2026-01-01' }),
            isOwner,
            favoritesCount: 0,
            favorites: [],
            stats: {},
        },
        global: { renderStubDefaultSlot: true, stubs: { AppLayout: appLayoutStub } },
    });
}

const statisticsLinks = (wrapper: ReturnType<typeof page>) =>
    wrapper.findAllComponents(SectionMoreLink).filter((link) => link.props('href') === route('statistics'));

beforeEach(() => {
    useMediaTypes();
});

describe('UserProfile', () => {
    it('leads its owner on to their statistics, in the heading and under the tiles', () => {
        expect(statisticsLinks(page(true)).map((link) => link.props('placement'))).toEqual(['heading', 'below']);
    });

    it('does not offer a visitor statistics of a library that is not theirs', () => {
        expect(statisticsLinks(page(false))).toHaveLength(0);
    });

    it('leads from the favourites to all of them, in the heading and under the shelf', async () => {
        const wrapper = page(false);
        await wrapper.setProps({ favorites: [mediaSummary()], favoritesCount: 1 });
        const links = wrapper.findAllComponents(SectionMoreLink);

        expect(links.map((link) => [link.props('label'), link.props('placement')])).toEqual([
            ['See all', 'heading'],
            ['See all', 'below'],
        ]);
        expect(new Set(links.map((link) => link.props('href')))).toEqual(new Set([route('users.favorites', { user: profile().username })]));
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const stat = { amount: 600, watched: 4, plays: 5, titles: 3, estimatedMinutes: null };
        const wrapper = mount(UserProfile, {
            props: {
                profile: profile({ memberSince: '2026-01-01', bio: 'Films on Fridays.', avatar: '/avatars/alex.jpg' }),
                isOwner: true,
                favoritesCount: 2,
                favorites: [
                    mediaSummary({ ref: '1', title: 'Dune', posterPath: '/dune.jpg' }),
                    mediaSummary({ type: 'show', ref: '2', title: 'Severance' }),
                ],
                stats: { movie: stat, show: stat, game: stat },
            },
            global: { stubs: { AppLayout: appLayoutStub } },
        });

        await expectAccessible(wrapper);
    });
});
