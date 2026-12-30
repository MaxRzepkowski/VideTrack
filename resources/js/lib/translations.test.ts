import StatTile from '@/components/dashboard/StatTile.vue';
import { pageTranslations, switchLanguage, textsOf } from '@/lib/translations';
import { useMediaTypes } from '@/test/factories';
import { flushPromises, mount } from '@vue/test-utils';
import { I18n, i18nVue, reset } from 'laravel-vue-i18n';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp } from 'vue';

const asked: string[] = [];
let answer: () => Promise<Response> = () => Promise.resolve(new Response('{}'));
const loaded: string[] = [];

vi.mock('@/lib/http', () => ({
    jsonFetch: (url: string) => {
        asked.push(url);

        return answer();
    },
}));

vi.mock('laravel-vue-i18n', async (importOriginal) => ({
    ...(await importOriginal<typeof import('laravel-vue-i18n')>()),
    loadLanguageAsync: (lang: string) => {
        loaded.push(lang);

        return Promise.resolve(lang);
    },
}));

function shell(locale: string): Document {
    const page = document.implementation.createHTMLDocument();
    page.body.innerHTML = '<div hidden data-translation-error><button type="button"></button></div>';
    const link = page.createElement('link');
    link.href = `http://localhost/lang/${locale}.json`;
    link.dataset.translations = locale;
    if (locale !== 'en') {
        link.dataset.fallback = 'en';
        link.dataset.fallbackUrl = '/lang/en.json';
    }
    page.head.append(link);

    return page;
}

const answers = (texts: Record<string, string>) => () => Promise.resolve(new Response(JSON.stringify(texts)));

beforeEach(() => {
    asked.length = 0;
    loaded.length = 0;
});

describe('pageTranslations', () => {
    it('only requests the selected language when the first response succeeds', async () => {
        answer = answers({ 'common.show_more': 'Meer tonen' });

        expect(await pageTranslations(shell('nl'))).toBe('nl');
        expect(textsOf('nl')).toEqual({ 'common.show_more': 'Meer tonen' });
        expect(await switchLanguage('nl', '/lang/nl.json')).toBe(true);
        expect(asked).toEqual(['http://localhost/lang/nl.json']);
    });

    it('offers a retry when neither language loads and rejects empty or malformed replies', async () => {
        // A fresh tab has no cached fallback from a previous visit.
        vi.resetModules();
        const fresh = await import('@/lib/translations');
        const page = shell('de');
        const retry = page.querySelector('button')!;
        answer = () => Promise.reject(new TypeError('Failed to fetch'));
        const ready = fresh.pageTranslations(page);
        await flushPromises();
        expect(asked).toEqual(['http://localhost/lang/de.json', '/lang/en.json']);
        expect(page.querySelector('[data-translation-error]')?.hasAttribute('hidden')).toBe(false);

        for (const body of ['{}', 'null', '["word"]', '{"word":42}', '<html>']) {
            answer = async () => new Response(body);
            retry.click();
            await flushPromises();
            expect(fresh.textsOf('de')).toEqual({});
            expect(fresh.textsOf('en')).toEqual({});
            expect(retry.hasAttribute('aria-busy')).toBe(false);
        }

        answer = answers({ 'common.show_more': 'Mehr anzeigen' });
        const before = asked.length;
        retry.click();
        retry.click();
        expect(await ready).toBe('de');
        expect(asked).toHaveLength(before + 1);
        expect(page.querySelector('[data-translation-error]')).toBeNull();
    });

    it('does not request English twice if it is already the selected language', async () => {
        vi.resetModules();
        const fresh = await import('@/lib/translations');
        const page = shell('en');
        answer = async () => new Response(null, { status: 503 });
        const ready = fresh.pageTranslations(page);
        await flushPromises();
        expect(asked).toEqual(['http://localhost/lang/en.json']);

        answer = answers({ 'common.show_more': 'Show more' });
        page.querySelector('button')!.click();
        expect(await ready).toBe('en');
        expect(asked).toHaveLength(2);
    });

    it('mounts the zero-minute tile in English on a 503 and can restore the preferred language on the next visit', async () => {
        const page = shell('pl');
        const english = { 'media.duration_term': ':value :unit', 'media.minute': 'minute|minutes' };
        answer = vi
            .fn()
            .mockResolvedValueOnce(new Response(null, { status: 503 }))
            .mockResolvedValueOnce(Response.json(english));

        const language = await pageTranslations(page);
        expect(language).toBe('en');
        expect(asked).toEqual(['http://localhost/lang/pl.json', '/lang/en.json']);
        expect(textsOf('pl')).toEqual({});
        expect(page.querySelector('[data-translation-error]')).toBeNull();

        reset();
        createApp({}).use(i18nVue, { lang: language, resolve: textsOf });
        I18n.getSharedInstance().loadLanguage(language);
        useMediaTypes();
        const tile = mount(StatTile, { props: { kind: 'movie' } });
        expect(tile.text()).toContain('0minutes');
        tile.unmount();

        answer = answers({ 'common.show_more': 'Pokaż więcej' });
        expect(await switchLanguage('pl', '/lang/pl.json')).toBe(true);
        expect(loaded).toEqual(['pl']);
        expect(textsOf('en')).toEqual(english);
    });
});

describe('switchLanguage', () => {
    it('speaks a language once its texts arrive, and fetches them only once', async () => {
        answer = answers({ 'common.show_more': 'Visa mer' });

        expect(await switchLanguage('sv', '/lang/sv.0123456789abcdef.json')).toBe(true);
        expect(await switchLanguage('sv', '/lang/sv.0123456789abcdef.json')).toBe(true);

        expect(asked).toEqual(['/lang/sv.0123456789abcdef.json']);
        expect(loaded).toEqual(['sv', 'sv']);
        expect(textsOf('sv')).toEqual({ 'common.show_more': 'Visa mer' });
    });

    it('keeps the language it speaks when no texts come', async () => {
        answer = () => Promise.reject(new TypeError('Failed to fetch'));

        expect(await switchLanguage('fr', '/lang/fr.0123456789abcdef.json')).toBe(false);
        expect(loaded).toEqual([]);
        expect(textsOf('fr')).toEqual({});

        answer = answers({ 'common.show_more': 'Afficher plus' });
        expect(await switchLanguage('fr', '/lang/fr.0123456789abcdef.json')).toBe(true);
        expect(loaded).toEqual(['fr']);
        expect(asked).toHaveLength(2);
    });
});
