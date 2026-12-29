import CalendarEntryCard from '@/components/calendar/CalendarEntryCard.vue';
import { mediaSummary, useMediaTypes, userPreferences } from '@/test/factories';
import { nth } from '@/test/lists';
import { setPageProps, setPreferences } from '@/test/page';
import type { CalendarEntry } from '@/types/media';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

const Link = { props: ['href'], template: '<a :href="href"><slot /></a>' };

function card(entry: CalendarEntry, props: { noImage?: boolean; siblings?: CalendarEntry[] } = {}) {
    return mount(CalendarEntryCard, {
        props: { entry, noImage: true, ...props },
        global: { stubs: { Link } },
    });
}

const episode = (season: number, number: number, fields: Parameters<typeof mediaSummary>[0] = {}): CalendarEntry => ({
    media: mediaSummary({
        type: 'episode',
        ref: `95396:${season}:${number}`,
        title: `Episode ${number}`,
        number,
        ...fields,
        extra: { seasonNumber: season, ...fields.extra },
    }),
    showTitle: 'Severance',
});

beforeEach(() => {
    useMediaTypes();
    setPageProps({ auth: { user: { id: 1, name: 'Alex', username: 'alex', preferences: userPreferences() } } });
});

describe('CalendarEntryCard', () => {
    it('links each issue of the day in reading order under its own series', () => {
        const issues = [
            {
                showTitle: 'The Signal',
                media: mediaSummary({ type: 'issue', ref: '10:51', title: 'Return', number: 2, extra: { issueNumber: '500A' } }),
            },
            { showTitle: 'The Signal', media: mediaSummary({ type: 'issue', ref: '10:23', title: '#0', number: 1, extra: { issueNumber: '0' } }) },
        ];
        const single = card(nth(issues, 1));
        expect(single.find('a').attributes('href')).toBe('/issue.details/10/23');
        expect(single.text().match(/#0/g)).toHaveLength(1);

        const batch = card(nth(issues, 0), { siblings: issues });
        expect(batch.text()).toContain('2 issues');
        expect(batch.findAll('a').map((link) => [link.text(), link.attributes('href')])).toEqual([
            ['The Signal', '/title.details/comic/10'],
            ['#0', '/issue.details/10/23'],
            [expect.stringMatching(/^#500A\s*Return$/), '/issue.details/10/51'],
        ]);
    });

    it("badges a game's DLC and names the game it belongs to", () => {
        const wrapper = card({
            media: mediaSummary({
                type: 'game',
                ref: '5000',
                title: 'The Master Trials',
                extra: { gameType: 'dlc', relatedTo: 'Breath of the Wild', platform: 'Switch, PC' },
            }),
            showTitle: null,
        });

        expect(wrapper.text()).toContain('The Master Trials');
        expect(wrapper.text()).toContain('Breath of the Wild');
        expect(wrapper.text()).toContain('Switch, PC');
        expect(wrapper.text()).toContain('DLC');
        expect(wrapper.text()).not.toContain('Game release');
    });

    it('marks the episode opening a season', () => {
        const wrapper = card({
            media: mediaSummary({
                type: 'episode',
                ref: '1399:2:1',
                number: 1,
                title: 'Opening',
                extra: { seasonNumber: 2, episodeBadge: 'season_premiere' },
            }),
            showTitle: 'Severance',
        });

        expect(wrapper.text()).toContain('Severance');
        expect(wrapper.text()).toContain('S02E01');
        expect(wrapper.text()).toContain('Season premiere');
    });
});

describe('a season dropping at once', () => {
    const drop = [episode(2, 3), episode(2, 1), episode(2, 2)];

    it('is one card for the show, its episodes listed in show order, each still reachable', () => {
        const wrapper = card(nth(drop, 0), { siblings: drop });

        expect(wrapper.findAll('a').map((link) => [link.text(), link.attributes('href')])).toEqual([
            ['Severance', '/season.details/95396/2'],
            [expect.stringMatching(/^S02E01\s*Episode 1$/), '/episode.details/95396/2/1'],
            [expect.stringMatching(/^S02E02\s*Episode 2$/), '/episode.details/95396/2/2'],
            [expect.stringMatching(/^S02E03\s*Episode 3$/), '/episode.details/95396/2/3'],
        ]);
        expect(wrapper.text()).toContain('3 episodes');
    });

    it('leads to the show when the episodes straddle two seasons', () => {
        const straddle = [episode(1, 10), episode(2, 1)];

        expect(card(nth(straddle, 0), { siblings: straddle }).find('a').attributes('href')).toBe('/show.details/95396');
    });

    it('stays a card of its own for a single episode, its code before its title', () => {
        const wrapper = card(episode(2, 5), { siblings: [episode(2, 5)] });

        expect(wrapper.find('a').attributes('href')).toBe('/episode.details/95396/2/5');
        expect(wrapper.text()).toMatch(/S02E05\s*Episode 5/);
    });
});

describe('what the card says beside the title', () => {
    it('names where it comes out and at what time', () => {
        const movie = mediaSummary({ title: 'Dune', releaseTime: '2026-10-10T19:00:00Z', extra: { releaseNote: 'Prime Video' } });

        expect(card({ media: movie, showTitle: null }).text()).toMatch(/Prime Video.*7:00 PM/);
    });

    it('says which followed person brought it, the first by name and the rest counted', () => {
        const movie = mediaSummary({ title: 'Dune', extra: { followedVia: ['Denis Villeneuve', 'Zendaya'] } });

        expect(card({ media: movie, showTitle: null }).text()).toContain('Because you follow Denis Villeneuve +1');
    });
});

describe('the picture on top', () => {
    const withImages = episode(2, 5, { backdropPath: '/still.jpg', extra: { seasonNumber: 2, showBackdrop: '/show.jpg' } });

    it("shows an episode with its show's backdrop, or its own still where the viewer prefers it", () => {
        expect(card(withImages, { noImage: false }).find('img').attributes('src')).toContain('/show.jpg');

        setPreferences({ calendar_episode_image: 'still' });

        expect(card(withImages, { noImage: false }).find('img').attributes('src')).toContain('/still.jpg');
    });

    it('tints a release without a backdrop in its cover colour', () => {
        const book = mediaSummary({ type: 'book', title: 'Sunrise', extra: { coverColor: '#335577' } });
        const wrapper = card({ media: book, showTitle: null }, { noImage: false });

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.find('[style*="linear-gradient"]').attributes('style')).toContain('#335577');
    });
});
