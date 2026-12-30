import { isLostAnswer } from '@/lib/failures';
import { jsonFetch } from '@/lib/http';
import { loadLanguageAsync } from 'laravel-vue-i18n';

type Texts = Record<string, string>;

// Every language the page has spoken, by locale: each is fetched once.
const languages = new Map<string, Texts>();

function isDictionary(data: unknown): data is Texts {
    if (!data || typeof data !== 'object' || Array.isArray(data)) {
        return false;
    }

    const texts = Object.values(data);

    return texts.length > 0 && texts.every((text) => typeof text === 'string');
}

async function prepareLanguage(locale: string, href: string): Promise<boolean> {
    if (languages.has(locale)) {
        return true;
    }

    try {
        const response = await jsonFetch(href);
        const data: unknown = response.ok ? await response.json() : null;

        if (!isDictionary(data)) {
            return false;
        }

        languages.set(locale, data);

        return true;
    } catch (error) {
        if (isLostAnswer(error)) {
            return false;
        }

        throw error;
    }
}

/**
 * The first render needs real templates. Blade supplies the retry prompt
 * in the reader's language so it works before Vue and i18n can start.
 */
export async function pageTranslations(page: Document = document): Promise<string> {
    const prompt = page.querySelector<HTMLElement>('[data-translation-error]');
    const retry = prompt?.querySelector('button');

    for (;;) {
        const link = page.querySelector<HTMLLinkElement>('link[data-translations]');
        const { translations, fallback, fallbackUrl } = link?.dataset ?? {};
        if (link?.href && translations && (await prepareLanguage(translations, link.href))) {
            prompt?.remove();

            return translations;
        }

        // Keep the fallback under its own locale so the next visit can restore the reader's language.
        if (fallback && fallbackUrl && (await prepareLanguage(fallback, fallbackUrl))) {
            prompt?.remove();

            return fallback;
        }

        if (!prompt || !retry) {
            throw new Error('Missing translation retry prompt.');
        }

        prompt.hidden = false;
        retry.removeAttribute('aria-busy');
        retry.focus();
        await new Promise<void>((resolve) => retry.addEventListener('click', () => resolve(), { once: true }));
        retry.setAttribute('aria-busy', 'true');
    }
}

/** What the i18n plugin reads a language from: the texts fetched for it. */
export function textsOf(locale: string): Texts {
    return languages.get(locale) ?? {};
}

/**
 * Speaks another language from now on, its texts fetched from `href` unless
 * the page has them already. When none come, the page keeps the language it
 * speaks rather than show keys; the answer says whether it switched.
 */
export async function switchLanguage(locale: string, href: string): Promise<boolean> {
    if (!(await prepareLanguage(locale, href))) {
        return false;
    }

    await loadLanguageAsync(locale);

    return true;
}
