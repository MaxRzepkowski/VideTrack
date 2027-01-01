import { formatDateTime } from '@/lib/format';
import { trans } from 'laravel-vue-i18n';

/** When a viewing or a drop was, in words: an entry nobody remembers the date of says so. */
export function viewingDate(at: string | null): string {
    return formatDateTime(at) ?? trans('common.date_unknown');
}
