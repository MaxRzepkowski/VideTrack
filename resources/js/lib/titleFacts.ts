import { languageName } from '@/lib/displayNames';
import type { MovieExtra } from '@/types/extras';

/**
 * The languages spoken in a film or a show as one detail line, named in the
 * reader's language; null when it has none. A title stored without their
 * codes shows the names it came with until it is refreshed.
 */
export function spokenLanguagesLine(extra: Pick<MovieExtra, 'spokenLanguages' | 'spokenLanguageCodes'>): string | null {
    const names = extra.spokenLanguageCodes?.map(languageName) ?? extra.spokenLanguages ?? [];

    return names.join(', ') || null;
}
