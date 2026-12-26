import { pageLocale } from '@/lib/pageContext';
import { trans } from 'laravel-vue-i18n';

/**
 * Countries that are no more, and the codes the catalogues file them under.
 * Intl either does not know the code or reads it as the country that took it
 * over, and a Soviet film is not a Russian one. The server names the same
 * codes for its filters (`App\Support\DisplayNames`).
 */
const FORMER_COUNTRIES: Record<string, (() => string) | undefined> = {
    AN: () => trans('common.country_netherlands_antilles'),
    BU: () => trans('common.country_burma'),
    CS: () => trans('common.country_serbia_and_montenegro'),
    DD: () => trans('common.country_east_germany'),
    SU: () => trans('common.country_soviet_union'),
    TP: () => trans('common.country_east_timor'),
    XC: () => trans('common.country_czechoslovakia'),
    XG: () => trans('common.country_east_germany'),
    YU: () => trans('common.country_yugoslavia'),
    ZR: () => trans('common.country_zaire'),
};

/** Language codes out of use, which Intl reads as another language's. */
const FORMER_LANGUAGES: Record<string, (() => string) | undefined> = {
    mo: () => trans('common.language_moldavian'),
    sh: () => trans('common.language_serbo_croatian'),
};

/**
 * An ISO 3166-1 code as a country name in the UI language. Falls back to the
 * code itself: Intl throws on codes it does not recognise, and a bare code on
 * screen beats an empty row.
 */
export function countryName(code: string): string {
    return FORMER_COUNTRIES[code]?.() ?? intlName(code, 'region');
}

/** A language tag as the language's name in the UI language; the tag itself where Intl does not know it. */
export function languageName(tag: string): string {
    return FORMER_LANGUAGES[tag]?.() ?? intlName(tag, 'language');
}

function intlName(code: string, type: 'region' | 'language'): string {
    try {
        return new Intl.DisplayNames([pageLocale()], { type }).of(code) ?? code;
    } catch {
        return code;
    }
}
