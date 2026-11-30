import CalendarSection from '@/components/dashboard/CalendarSection.vue';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import type { CalendarDay } from '@/types/media';
import { shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const SLOTS = 5;

function days(count: number): CalendarDay[] {
    return Array.from({ length: count }, (_, index) => ({
        date: `2026-10-${String(11 + index).padStart(2, '0')}`,
        entries: [{ media: mediaSummary({ type: 'movie', ref: String(index + 1), title: `Movie ${index + 1}` }), showTitle: null }],
        events: [],
    }));
}

/** The empty places of the wide row, by the width they take: a day with a poster or a bare one. */
function emptyPlaces(count: number) {
    const places = shallowMount(CalendarSection, { props: { days: days(count), slots: SLOTS } }).findAll('[data-empty-day]');

    expect(places.every((place) => place.attributes('aria-hidden') === 'true')).toBe(true);

    return {
        withPoster: places.filter((place) => place.classes('wide:flex-[1_1_7rem]')).length,
        bare: places.filter((place) => place.classes('wide:flex-1')).length,
    };
}

describe('CalendarSection', () => {
    it('keeps the place of every day that did not come, so one day does not take the whole row', () => {
        expect(emptyPlaces(1)).toEqual({ withPoster: 1, bare: 3 });
    });

    it('leaves only bare places once both days with a poster are there', () => {
        expect(emptyPlaces(3)).toEqual({ withPoster: 0, bare: 2 });
    });

    it('adds no empty place to a full row', () => {
        expect(emptyPlaces(SLOTS)).toEqual({ withPoster: 0, bare: 0 });
    });
});
