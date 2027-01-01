import { hasProgress, progressFromInput, progressToInput } from '@/lib/progress';
import type { WhenMode } from '@/lib/watchedModal';
import type { MediaSummary, PlayCorrection, PlayEntry, WatchedAtChoice } from '@/types/media';

/**
 * What a corrected entry sends: only what was changed, so hours shown
 * rounded and a day without an hour stay as they were recorded.
 */
export function entryCorrection(
    media: MediaSummary,
    play: PlayEntry,
    when: { mode: WhenMode; at: WatchedAtChoice },
    input: string | number,
): PlayCorrection | null {
    const dated = when.mode !== 'recorded' && !(when.at === 'unknown' && play.watchedAt === null);
    const counted = hasProgress(media) && String(input) !== progressToInput(media, play.amount);

    return dated || counted ? { ...(dated ? { watched_at: when.at } : {}), ...(counted ? { amount: progressFromInput(media, input) } : {}) } : null;
}
