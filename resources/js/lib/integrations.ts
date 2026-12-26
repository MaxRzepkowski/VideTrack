import { countLabel } from '@/lib/counts';
import type { ConnectionCard, IntegrationRef, IntegrationsPage } from '@/types/integrations';
import { trans } from 'laravel-vue-i18n';

/** What each account source holds right now, by source code: null for none. */
export type HeldAccounts = Record<string, ConnectionCard | null>;

/** One card's address on the page and in the DOM: a server and an account may share a code. */
export function integrationKey(ref: IntegrationRef): string {
    return `${ref.kind}-${ref.code}`;
}

/**
 * The page's two sections as they stand. The server orders both (what is
 * set up by when, the rest by name); an account connected on the card since
 * moves to the end of what is set up, as the newest, without a reload.
 */
export function integrationSections(page: IntegrationsPage, held: HeldAccounts): { connected: IntegrationRef[]; available: IntegrationRef[] } {
    const joined = (ref: IntegrationRef): boolean => ref.kind === 'account' && held[ref.code] != null;

    return {
        connected: [...page.connected, ...page.available.filter(joined)],
        available: page.available.filter((ref) => !joined(ref)),
    };
}

/** What every account card holds as the page props say, for the page to keep while cards connect. */
export function heldAccounts(page: IntegrationsPage): HeldAccounts {
    return Object.fromEntries(page.accounts.map((account) => [account.code, account.connect.connection]));
}

export const MINUTES_IN_HOUR = 60;
export const MINUTES_IN_DAY = 1440;

/** How often a source imports on its own, as the card says it: daily, hourly, or every so many minutes. */
export function importPace(minutes: number): string {
    if (minutes >= MINUTES_IN_DAY) {
        return trans('common.daily');
    }

    return minutes >= MINUTES_IN_HOUR ? trans('common.hourly') : countLabel('common.every_count_minutes', minutes);
}

/** Seconds left on a device code when a screen reader is told it is running out. */
const LAST_MINUTE = 60;

/**
 * What a screen reader hears of a device code being waited on. The clock
 * ticks every second on screen; read out, it would talk over everything, so
 * it says only where it stands: waiting, then the last minute.
 */
export function deviceCodeNotice(secondsLeft: number): string {
    return secondsLeft > LAST_MINUTE ? trans('import.waiting_for_approval') : trans('import.the_code_is_valid_for_one_more_minute');
}
