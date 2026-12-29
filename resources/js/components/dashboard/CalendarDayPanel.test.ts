import CalendarDayPanel from '@/components/dashboard/CalendarDayPanel.vue';
import type { CalendarEntryGroup } from '@/lib/calendar';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import { nth } from '@/test/lists';
import type { CalendarEntry } from '@/types/media';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const group = (entry: CalendarEntry): CalendarEntryGroup => ({ key: `${entry.media.type}:${entry.media.ref}`, entries: [entry] });

const EPISODE: CalendarEntry = {
    media: mediaSummary({ type: 'episode', ref: '95396:2:5', title: 'Trojan’s Horse', extra: { showPoster: '/severance.jpg' } }),
    showTitle: 'Severance',
};
const MOVIE: CalendarEntry = { media: mediaSummary({ type: 'movie', ref: '1', title: 'Dune', posterPath: '/dune.jpg' }), showTitle: null };
const BOOK: CalendarEntry = { media: mediaSummary({ type: 'book', ref: 'b1', title: 'Sunrise', extra: { coverColor: '#335577' } }), showTitle: null };

function day(groups: CalendarEntryGroup[]) {
    return mount(CalendarDayPanel, {
        props: { label: 'Today', date: '2026-10-10', groups },
        global: {
            stubs: { CalendarDayHeading: true, CalendarEntryCard: { props: ['entry'], template: '<div tabindex="0">{{ entry.media.title }}</div>' } },
        },
    });
}

const poster = (wrapper: ReturnType<typeof day>) => wrapper.find('img');

describe('CalendarDayPanel', () => {
    it('uses the comic colour when an issue is missing its cover', () => {
        const wrapper = day([group({ media: mediaSummary({ type: 'issue', ref: '10:51' }), showTitle: 'The Signal' })]);

        expect(wrapper.find('[style*="linear-gradient"]').attributes('style')).toContain('var(--color-media-comic)');
    });

    it("shows the day's first release, an episode by its show's poster", () => {
        const image = poster(day([group(EPISODE), group(MOVIE)]));

        expect(image.attributes('src')).toContain('/severance.jpg');
        // The release's name stands beside it in the list: the poster says nothing more.
        expect(image.attributes('alt')).toBe('');
    });

    it('swaps the poster to the release the viewer points at or tabs to, and keeps it there', async () => {
        const wrapper = day([group(EPISODE), group(MOVIE)]);
        await nth(wrapper.findAll('[tabindex]'), 1).trigger('mouseenter');
        expect(poster(wrapper).attributes('src')).toContain('/dune.jpg');

        await wrapper.trigger('mouseleave');
        expect(poster(wrapper).attributes('src')).toContain('/dune.jpg');

        await nth(wrapper.findAll('[tabindex]'), 0).trigger('focusin');
        expect(poster(wrapper).attributes('src')).toContain('/severance.jpg');
    });

    it('goes back to the first release when the day holds other ones', async () => {
        const wrapper = day([group(EPISODE), group(MOVIE)]);
        await nth(wrapper.findAll('[tabindex]'), 1).trigger('mouseenter');

        await wrapper.setProps({ groups: [group(MOVIE), group(EPISODE)] });

        expect(poster(wrapper).attributes('src')).toContain('/dune.jpg');
    });

    it("tints a release without art in its cover's colour", () => {
        const wrapper = day([group(BOOK)]);

        expect(poster(wrapper).exists()).toBe(false);
        expect(wrapper.find('[style*="linear-gradient"]').attributes('style')).toContain('#335577');
    });

    it('stays neutral on a day with nothing in it', () => {
        expect(day([]).find('[style*="linear-gradient"]').attributes('style')).toContain('var(--color-line)');
    });
});
