import { failureOf } from '@/lib/http';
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

/**
 * A write sent and its answer read, or null when it did not land: a refusal
 * is told in the server's words, a lost answer as such. Never a silent
 * revert.
 */
export async function landed<T>(send: () => Promise<Response>, read: (response: Response) => Promise<T> | T): Promise<T | null> {
    try {
        const response = await send();

        if (!response.ok) {
            reportFailure(await failureOf(response));

            return null;
        }

        return await read(response);
    } catch (error) {
        if (!isLostAnswer(error)) {
            throw error;
        }

        reportFailure();

        return null;
    }
}
