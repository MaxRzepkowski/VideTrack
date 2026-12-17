import { leavePush } from '@/lib/push';
import { router } from '@inertiajs/vue3';

/**
 * Signs the account out of this browser, push included: a shared computer
 * stops showing the account's notifications. Whatever goes wrong with push,
 * the sign-out still goes.
 */
export async function signOut(): Promise<void> {
    let endpoint: string | null = null;

    try {
        endpoint = await leavePush();
    } finally {
        router.post(route('logout'), endpoint === null ? {} : { endpoint });
    }
}
