import FactTilesSection from '@/components/media/FactTilesSection.vue';
import MediaTitleHeader from '@/components/media/MediaTitleHeader.vue';
import OverviewSection from '@/components/media/OverviewSection.vue';
import GameDetails from '@/pages/media/GameDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { chipLabels, detailValue } from '@/test/details';
import { mediaDetails, mediaSummary, useMediaTypes, userState, video, type MediaDetailsFields } from '@/test/factories';
import { setPageProps } from '@/test/page';
import { titlePageStubs } from '@/test/stubs';
import type { GameExtra } from '@/types/extras';
import type { MediaDetails } from '@/types/media';
import { mount, shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const game = (fields: MediaDetailsFields<GameExtra> = {}): MediaDetails<GameExtra> =>
    mediaDetails<GameExtra>({ type: 'game', ref: '1942', provider: 'igdb', title: 'The Witcher 3', ...fields });

function page(details: MediaDetails<GameExtra>) {
    return shallowMount(GameDetails, {
        props: { game: details },
        global: { stubs: { ...titlePageStubs, Link: false } },
    });
}

const header = (details: MediaDetails<GameExtra>) => page(details).findComponent(MediaTitleHeader);

describe('the header', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const dlc = (ref: string, title: string) =>
            mediaSummary({ type: 'game', ref, provider: 'igdb', title, year: 2016, posterPath: `/${ref}.jpg` });
        const details = game({
            year: 2015,
            posterPath: '/witcher.jpg',
            backdropPath: '/velen.jpg',
            releaseDate: '2015-05-19',
            status: 'released',
            certification: 'PEGI 18',
            communityRating: 9.3,
            overview: 'Geralt of Rivia searches for his adopted daughter across a war-torn continent.',
            genres: ['Role-playing (RPG)', 'Adventure'],
            videos: [video({ name: 'Launch Trailer' })],
            backdrops: ['/velen.jpg', '/novigrad.jpg'],
            posters: ['/witcher.jpg'],
            related: [mediaSummary({ type: 'game', ref: '1020', provider: 'igdb', title: 'Grand Theft Auto V', year: 2013 })],
            platformReleases: [{ date: '2015-05-19', platform: 'PC', status: null, region: 'worldwide', precision: 'day' }],
            extra: {
                storyline: 'The Wild Hunt pursues Ciri across the Northern Kingdoms.',
                platforms: ['PC', 'PlayStation 4'],
                platformLinks: [{ ref: '6', name: 'PC' }],
                gameModes: ['Single player'],
                perspectives: ['Third person'],
                engines: ['REDengine 3'],
                franchises: ['The Witcher'],
                franchiseLinks: [{ ref: '452', name: 'The Witcher' }],
                languages: [
                    { locale: 'en', audio: true, subtitles: true, interface: true },
                    { locale: 'pl', audio: true, subtitles: true, interface: true },
                ],
                multiplayer: [],
                criticsRating: { score: 93, count: 120 },
                playersRating: { score: 92, count: 3000 },
                stores: [
                    { store: 'steam', url: 'https://store.steampowered.com/app/292030', subscription: false },
                    { store: 'gamepass', url: 'https://www.xbox.com/games/witcher-3', subscription: true },
                ],
                ageRatings: [
                    { board: 'ESRB', rating: 'M', descriptors: ['Blood and Gore'], synopsis: null },
                    { board: 'PEGI', rating: '18', descriptors: ['Violence'], synopsis: null },
                ],
                timeToBeat: { hastily: 3000, normally: 6000, completely: 10000 },
                developerLinks: [{ name: 'CD Projekt Red', kind: 'company', ref: '908', provider: 'igdb', logoPath: null }],
                publisherLinks: [{ name: 'CD Projekt', kind: 'company', ref: '38', provider: 'igdb', logoPath: null }],
                dlcs: [dlc('11', 'Hearts of Stone'), dlc('12', 'Blood and Wine')],
                editions: [dlc('13', 'Game of the Year Edition')],
                otherReleases: [dlc('14', 'Complete Edition')],
            },
        });

        const wrapper = mount(GameDetails, {
            props: {
                game: details,
                collection: { provider: 'igdb', ref: '452', name: 'The Witcher', backdropPath: null, partCount: 4, partType: 'game' },
                otherMedia: [
                    {
                        relation: 'based_on',
                        label: null,
                        media: mediaSummary({ type: 'book', ref: '1', provider: 'hardcover', title: 'The Last Wish' }),
                    },
                ],
                shownAt: [
                    {
                        provider: 'igdb',
                        ref: '7',
                        name: 'E3 2014',
                        startsAt: '2014-06-09T17:00:00Z',
                        endsAt: '2014-06-09T19:00:00Z',
                        liveStreamUrl: null,
                        logoPath: '/e3.png',
                    },
                ],
                recentlyViewed: [mediaSummary({ type: 'game', ref: '20', provider: 'igdb', title: 'Cyberpunk 2077', year: 2020 })],
            },
            global: { stubs: titlePageStubs },
        });

        await expectAccessible(wrapper);
    });

    it("chips the kind of release, the viewer's age rating and a status other than released", () => {
        const chips = header(game({ status: 'early_access', certification: 'PEGI 18', extra: { gameType: 'remaster' } })).props('chips');

        expect(chipLabels(chips)).toEqual(['Remaster', 'PEGI 18', 'Early Access']);
    });

    it("opens the age rating onto every board's, with the viewer's board's mark on the chip", () => {
        const chips = header(
            game({
                certification: 'PEGI 18',
                extra: {
                    ageRatings: [
                        { board: 'ESRB', rating: 'M', descriptors: ['Blood and Gore'], synopsis: null },
                        { board: 'PEGI', rating: '18', descriptors: ['Violence'], synopsis: null },
                    ],
                },
            }),
        ).props('chips');
        const rated = chips.find((chip) => typeof chip === 'object' && 'certification' in chip);

        if (typeof rated !== 'object' || !('certification' in rated)) {
            throw new Error('No age rating chip.');
        }

        expect(rated.image?.src).toBe('/images/age-ratings/pegi/18.png');
        expect(rated.rows?.map((row) => `${row.name} ${row.code}`)).toEqual(['ESRB M', 'PEGI 18']);
    });

    it('chips nothing for a released game with no rating', () => {
        expect(header(game({ status: 'released' })).props('chips')).toEqual([]);
    });

    it('tells critics and players apart behind the score', () => {
        const ratings = { criticsRating: { score: 9.2, count: 1 }, playersRating: { score: 8.1, count: 2400 } };

        expect(header(game({ extra: ratings })).props('ratingHint')).toEqual([
            { label: 'Critics', value: '92% – 1 review' },
            { label: 'Players', value: '81% – 2,400 ratings' },
        ]);
    });

    it('leaves out whoever has not rated it', () => {
        expect(header(game({ extra: { playersRating: { score: 8.1, count: 2400 } } })).props('ratingHint')).toEqual([
            { label: 'Players', value: '81% – 2,400 ratings' },
        ]);
    });

    it('links a DLC back to the game it belongs to', () => {
        const heartsOfStone = game({ ref: '27046', title: 'Hearts of Stone', extra: { parentGameRef: '1942', parentGameTitle: 'The Witcher 3' } });

        expect(header(heartsOfStone).props('parentLink')).toEqual({ href: '/title.details/game/1942', label: 'The Witcher 3' });
        expect(header(game()).props('parentLink')).toBeNull();
    });

    it('links each platform and franchise to its page', () => {
        const rows = header(
            game({
                extra: {
                    platforms: ['PC', 'Switch'],
                    platformLinks: [{ ref: '6', name: 'PC' }],
                    franchises: ['The Witcher'],
                    franchiseLinks: [{ ref: '1', name: 'The Witcher' }],
                },
            }),
        ).props('detailRows');

        expect(detailValue(rows, 'Platforms')).toBe('PC, Switch');
        expect(rows.find((row) => row.label === 'Platforms')?.links).toEqual([{ name: 'PC', href: '/platforms.show/igdb/6' }]);
        expect(rows.find((row) => row.label === 'Franchises')?.links).toEqual([{ name: 'The Witcher', href: '/franchises.show/igdb/1' }]);
    });
});

describe('the page body', () => {
    it('names a studio that both made and published the game once, with both roles', () => {
        const cdProjekt = { name: 'CD Projekt Red', kind: 'company', ref: '908', provider: 'igdb', logoPath: null } as const;
        const people = page(
            game({ extra: { developerLinks: [cdProjekt], publisherLinks: [cdProjekt, { ...cdProjekt, name: 'Bandai Namco', ref: '248' }] } }),
        )
            .findComponent(OverviewSection)
            .props('people');

        expect((people ?? []).map(({ name, roles }) => [name, roles])).toEqual([
            ['CD Projekt Red', ['Developer', 'Publisher']],
            ['Bandai Namco', ['Publisher']],
        ]);
    });

    it('shows the paces to beat it the provider knows, and no tiles without any', () => {
        const tiles = (details: MediaDetails<GameExtra>) =>
            page(details)
                .findComponent(FactTilesSection)
                .props('tiles')
                .map((tile) => tile.label);

        expect(tiles(game({ extra: { timeToBeat: { hastily: 1500, normally: null, completely: 10200 } } }))).toEqual(['Rushed', 'Completionist']);
        expect(tiles(game())).toEqual([]);
    });

    it('says which edition of the game the viewer has, as a fact, not as this game', () => {
        const goty = mediaSummary({ type: 'game', ref: '11169', provider: 'igdb', title: 'Game of the Year Edition' });
        setPageProps({ userStates: { 'game:11169': userState({ watched: true, plays: 1 }) } });

        const note = page(game({ extra: { editions: [goty] } })).find('[href="/title.details/game/11169"]');

        expect(note.text()).toBe('You have this game as Game of the Year Edition – Completed');
    });

    it('says nothing of editions the viewer has not touched', () => {
        const goty = mediaSummary({ type: 'game', ref: '11169', provider: 'igdb', title: 'Game of the Year Edition' });

        expect(page(game({ extra: { editions: [goty] } })).text()).not.toContain('You have this game as');
    });
});
