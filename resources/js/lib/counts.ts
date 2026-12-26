import { formatNumber } from '@/lib/format';
import { transChoice } from 'laravel-vue-i18n';

/**
 * How many of something, spelled out ("1,203 episodes"): the plural form goes
 * by the number, the number itself is written as the reader's language groups
 * it.
 *
 * `transChoice` assigns the bare digits to `count` over whatever it was given,
 * so the formatted one is a property that keeps its value.
 */
export function countLabel(key: string, count: number, replacements: Record<string, string> = {}): string {
    const formatted = formatNumber(count);

    return transChoice(key, count, {
        ...replacements,
        get count(): string {
            return formatted;
        },
        set count(_digits: string) {},
    });
}
