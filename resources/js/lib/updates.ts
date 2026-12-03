import { formatDateTime } from '@/lib/format';
import { levelLook, statusLook } from '@/lib/tasks';
import type { UpdateState, VersionStatus } from '@/types/generated';
import { CircleArrowUp, type LucideIcon } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';

/** What is said under the version: the answer, a quieter line beneath it, and the release page when there is a newer one. */
export interface VersionLine {
    text: string;
    detail?: string;
    url?: string;
}

/** A field the server sends with the state that reads it; its absence is a broken answer, not an empty word. */
function required(value: string | null, field: string): string {
    if (value === null) {
        throw new Error(`A version status in this state carries ${field}.`);
    }

    return value;
}

// Unchecked reads as checking: the tab asks as soon as it opens.
function commonLine(status: VersionStatus): VersionLine | null {
    switch (status.state) {
        case 'unchecked':
            return { text: trans('settings.checking_for_updates') };
        case 'up-to-date':
            return {
                text: trans('settings.version_up_to_date'),
                detail: trans('settings.version_checked_at', { time: required(formatDateTime(status.checkedAt), 'checkedAt') }),
            };
        default:
            return null;
    }
}

/** What the admin reads under the version: every state, a newer release linked to its page. */
export function adminVersionLine(status: VersionStatus): VersionLine | null {
    switch (status.state) {
        case 'behind':
            return { text: trans('common.version_is_available', { version: required(status.latest, 'latest') }), url: required(status.url, 'url') };
        case 'unanswered':
            return { text: trans('settings.update_check_failed') };
        case 'off':
            return { text: trans('settings.update_check_off') };
        case 'from-source':
            return { text: trans('settings.version_from_source') };
        default:
            return commonLine(status);
    }
}

/**
 * What anyone else reads: whether it is the newest version, and who to ask
 * when it is not. A failed or switched-off check is nothing they can act on.
 */
export function memberVersionLine(status: VersionStatus): VersionLine | null {
    return status.state === 'behind'
        ? {
              text: trans('common.version_is_available', { version: required(status.latest, 'latest') }),
              detail: trans('settings.contact_your_administrator'),
          }
        : commonLine(status);
}

/** @view How the line under the version reads: its colour, and the icon of a state worth noticing. */
export interface VersionLook {
    tone: string;
    icon?: LucideIcon;
    spin?: boolean;
}

/**
 * The answer the reader came for stands out, in the looks the instance's
 * other pages give the same meaning: checking as a task at work, current as a
 * check that passed, an unanswered ask as a warning. A newer release takes the
 * brand's colour, being what the admin acts on. A check switched off or a
 * build from source is said quietly: nothing is wrong.
 */
export function versionLook(state: UpdateState): VersionLook {
    switch (state) {
        case 'unchecked':
            return statusLook('started');
        case 'up-to-date':
            return levelLook('ok');
        case 'behind':
            return { tone: 'text-brand-soft', icon: CircleArrowUp };
        case 'unanswered':
            return levelLook('warning');
        case 'off':
        case 'from-source':
            return { tone: 'text-ink-muted' };
    }
}
