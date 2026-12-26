import { trans } from 'laravel-vue-i18n';

/**
 * What a page says when it has nothing to show: the search that found
 * nothing, the filters that let nothing through, and only without either
 * that there is nothing yet.
 */
export function emptyResults(narrowed: { q?: string | null; filtered: boolean }, otherwise: string): string {
    if (narrowed.q) {
        return trans('common.no_results_for_query', { query: narrowed.q });
    }

    return narrowed.filtered ? trans('common.nothing_matches_these_filters') : otherwise;
}
