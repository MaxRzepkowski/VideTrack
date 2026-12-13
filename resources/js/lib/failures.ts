import { trans } from 'laravel-vue-i18n';
import { toast } from 'vue-sonner';

/**
 * Whether a thrown error is a request that never got an answer (offline, the
 * server down) or got one in no JSON (a proxy's error page): the user's news.
 * Anything else is a bug, and goes on up.
 */
export function isLostAnswer(error: unknown): boolean {
    return error instanceof TypeError || error instanceof SyntaxError;
}

/**
 * Tells the user a request did not land, never a silent revert: in the
 * server's words where it gave any (a refusal says why; trying again would not
 * help), else that something went wrong.
 */
export function reportFailure(reason: string | null = null): void {
    toast.error(reason ?? trans('common.something_went_wrong_please_try_again'));
}
