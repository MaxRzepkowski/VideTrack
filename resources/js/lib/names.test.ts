import { listed } from '@/lib/names';
import { setPageProps } from '@/test/page';
import { describe, expect, it } from 'vitest';

describe('listed', () => {
    it('joins names the way the language of the page does', () => {
        expect(listed(['Dune'])).toBe('Dune');
        expect(listed(['Dune', 'Alien'])).toBe('Dune and Alien');

        setPageProps({ languageTag: 'pl' });
        expect(listed(['Dune', 'Alien'])).toBe('Dune i Alien');
    });
});
