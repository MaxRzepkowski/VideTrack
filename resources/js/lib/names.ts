import { pageLocale } from '@/lib/pageContext';

/** Names in one sentence, joined as the page's language does: "Dune, Alien and Arrival". */
export function listed(names: string[]): string {
    return new Intl.ListFormat(pageLocale(), { type: 'conjunction' }).format(names);
}
