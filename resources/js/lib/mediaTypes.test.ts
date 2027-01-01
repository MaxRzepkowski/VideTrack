import {
    hasCycles,
    hasUserStatus,
    inPersonPageOrder,
    inRegistryOrder,
    kindGlyph,
    kindPlural,
    kindsLabel,
    MEDIA_TYPE_META,
    mediaTypeDefinition,
    mediaTypeMeta,
    rootMediaTypes,
    rootType,
    usesIssues,
} from '@/lib/mediaTypes';
import { MEDIA_TYPES, mediaSummary, useMediaTypes } from '@/test/factories';
import { readFileSync } from 'node:fs';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

describe('mediaTypeMeta', () => {
    it('gives every registry type a label, glyph and colour token', () => {
        for (const { code } of MEDIA_TYPES) {
            const meta = mediaTypeMeta(code);

            expect(meta.label()).not.toContain('.');
            expect(meta.color).toMatch(/^var\(--color-media-/);
        }

        expect(mediaTypeMeta('movie').plural()).toBe('Movies');
    });

    it('counts titles with the digits grouped', () => {
        expect(mediaTypeMeta('episode').count(1203)).toBe('1,203 episodes');
        expect(mediaTypeMeta('movie').count(1)).toBe('1 movie');
    });

    it('falls back to the show entry for a type it does not know', () => {
        expect(mediaTypeMeta('podcast')).toBe(MEDIA_TYPE_META.show);
    });
});

describe('the ground of a type badge', () => {
    const css = readFileSync('resources/css/app.css', 'utf8');

    function luminance(token: string): number {
        const hex = new RegExp(`--color-${token}: #([0-9a-f]{6});`).exec(css)?.[1];

        if (hex === undefined) {
            throw new Error(`No colour token named ${token}`);
        }

        const [red = 0, green = 0, blue = 0] = [0, 2, 4]
            .map((start) => parseInt(hex.slice(start, start + 2), 16) / 255)
            .map((channel) => (channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4));

        return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
    }

    it.each(MEDIA_TYPES.map(({ code }) => code))('keeps the light label of a %s readable', (code) => {
        const ground = luminance(mediaTypeMeta(code).background.replace(/^bg-/, ''));

        expect((luminance('ink') + 0.05) / (ground + 0.05)).toBeGreaterThanOrEqual(4.5);
    });
});

describe('definitions from the registry', () => {
    it('recognises a reading hierarchy by its unit, including its individually playable leaves', () => {
        expect(usesIssues('comic')).toBe(true);
        expect(usesIssues('issue')).toBe(true);
        expect(usesIssues('book')).toBe(false);
        expect(usesIssues('episode')).toBe(false);
        useMediaTypes([
            { ...mediaTypeDefinition('comic'), code: 'serial', childType: 'part' },
            { ...mediaTypeDefinition('issue'), code: 'part', parentType: 'serial' },
        ]);
        expect(usesIssues('part')).toBe(true);
        expect(usesIssues('serial')).toBe(true);
        expect(usesIssues('comic')).toBe(false);
    });

    it('reads what a type can do', () => {
        expect(hasCycles('movie')).toBe(false);
        expect(hasCycles('comic')).toBe(true);
        expect(hasCycles('issue')).toBe(true);
        expect(hasCycles('season')).toBe(true);
        expect(rootType('episode')).toBe('show');
        expect(rootType('issue')).toBe('comic');
        expect(rootType('game')).toBe('game');
        expect(mediaTypeDefinition('game').progressUnit).toBe('minutes');
        expect(mediaTypeDefinition('season').parentType).toBe('show');
        expect(hasUserStatus(mediaSummary({ type: 'show' }))).toBe(true);
        expect(hasUserStatus(mediaSummary({ type: 'episode' }))).toBe(false);
    });

    it('lets a type this instance does not run do nothing', () => {
        useMediaTypes(MEDIA_TYPES.filter((type) => type.code !== 'game'));

        expect(mediaTypeDefinition('game')).toEqual({
            code: 'game',
            parentType: null,
            childType: null,
            playable: false,
            userStatus: false,
            progressUnit: null,
            ownPage: false,
            genreBrowsable: false,
        });
    });

    it('orders codes the way the registry does, unknown ones last as they came', () => {
        expect(inRegistryOrder(['book', 'movie', 'podcast', 'show', 'zine'])).toEqual(['show', 'movie', 'book', 'podcast', 'zine']);
        expect(inRegistryOrder(new Set(['game', 'show']))).toEqual(['show', 'game']);
    });

    it('names the types a title is stored under as a whole, in the registry order', () => {
        expect(rootMediaTypes()).toEqual(MEDIA_TYPES.filter((type) => type.parentType === null).map((type) => type.code));
        expect(rootMediaTypes()).not.toContain('season');
        expect(rootMediaTypes()).not.toContain('episode');
    });

    it("puts films before shows on a person's page, the rest in the registry's order", () => {
        expect(inPersonPageOrder(['book', 'show', 'game', 'movie'])).toEqual(['movie', 'show', 'game', 'book']);
        expect(inPersonPageOrder(new Set(['book', 'show']))).toEqual(['show', 'book']);
    });
});

describe('naming kinds', () => {
    it('names a media type and the kinds beside them in their plural', () => {
        expect(kindPlural('movie')).toBe('Movies');
        expect(kindPlural('person')).toBe('People');
        expect(kindPlural('collection')).toBe('Collections');
    });

    it('names a group of kinds in the registry order, with the language conjunction', () => {
        expect(kindsLabel(['movie', 'show'])).toBe('Shows and movies');
        expect(kindsLabel(['company'])).toBe('Companies');
    });

    it('draws a media type with its own glyph and colour, and people in the app colour', () => {
        expect(kindGlyph('game')).toEqual({ icon: MEDIA_TYPE_META.game?.icon, color: MEDIA_TYPE_META.game?.color });
        expect(kindGlyph('person').color).toBe('var(--color-brand-soft)');
        expect(kindGlyph('person').icon).not.toBe(kindGlyph('company').icon);
    });
});
