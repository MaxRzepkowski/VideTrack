import { countryName, languageName } from '@/lib/displayNames';
import { setPageProps } from '@/test/page';
import { loadLanguageAsync } from 'laravel-vue-i18n';
import { describe, expect, it } from 'vitest';

const inPolish = () => setPageProps({ locale: 'pl', languageTag: 'pl-PL' });

describe('countryName', () => {
    it('names a country in the UI language and falls back to the code', () => {
        expect(countryName('PL')).toBe('Poland');
        inPolish();
        expect(countryName('PL')).toBe('Polska');
        expect(countryName('not-a-code')).toBe('not-a-code');
    });

    it.each([
        ['AN', 'Antyle Holenderskie'],
        ['BU', 'Birma'],
        ['CS', 'Serbia i Czarnogóra'],
        ['DD', 'Niemcy Wschodnie'],
        ['SU', 'Związek Radziecki'],
        ['TP', 'Timor Wschodni'],
        ['XC', 'Czechosłowacja'],
        ['XG', 'Niemcy Wschodnie'],
        ['YU', 'Jugosławia'],
        ['ZR', 'Zair'],
    ])('names %s, a country that is no more, by its own name', async (code, name) => {
        await loadLanguageAsync('pl');
        inPolish();

        expect(countryName(code)).toBe(name);
    });
});

describe('languageName', () => {
    it('names a language in the UI language and falls back to the tag', () => {
        expect(languageName('ja')).toBe('Japanese');
        inPolish();
        expect(languageName('ja')).toBe('japoński');
        expect(languageName('not a tag')).toBe('not a tag');
    });

    it('keeps the name of a language whose code went out of use', async () => {
        await loadLanguageAsync('pl');
        inPolish();

        expect(languageName('sh')).toBe('serbsko-chorwacki');
        expect(languageName('mo')).toBe('mołdawski');
    });
});
