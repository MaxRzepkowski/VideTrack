import MediaTypeBadge from '@/components/media/MediaTypeBadge.vue';
import { CalendarDays } from '@lucide/vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import type { Component } from 'vue';

const glyph = (type: string, icon?: Component) => mount(MediaTypeBadge, { props: { type, icon } }).find('svg').classes();

describe('MediaTypeBadge', () => {
    it("draws a game's own glyph a step larger, and any other glyph as the rest", () => {
        expect(glyph('game')).toContain('size-4');
        expect(glyph('movie')).toContain('size-3.25');
        expect(glyph('game', CalendarDays)).toContain('size-3.25');
    });

    it('names a type it does not know by its code', () => {
        expect(mount(MediaTypeBadge, { props: { type: 'podcast' } }).text()).toBe('podcast');
    });
});
