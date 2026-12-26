import { spokenLanguagesLine } from '@/lib/titleFacts';
import { setPageProps } from '@/test/page';
import { describe, expect, it } from 'vitest';

describe('spokenLanguagesLine', () => {
    it('names the languages in the reader’s language', () => {
        setPageProps({ locale: 'pl', languageTag: 'pl-PL' });

        expect(spokenLanguagesLine({ spokenLanguages: ['German', 'Cantonese'], spokenLanguageCodes: ['de', 'yue'] })).toBe('niemiecki, kantoński');
    });

    it('keeps the names it came with on a title stored without the codes', () => {
        expect(spokenLanguagesLine({ spokenLanguages: ['German', 'English'] })).toBe('German, English');
    });

    it('is no line at all without a language', () => {
        expect(spokenLanguagesLine({})).toBeNull();
        expect(spokenLanguagesLine({ spokenLanguages: ['No Language'], spokenLanguageCodes: [] })).toBeNull();
    });
});
