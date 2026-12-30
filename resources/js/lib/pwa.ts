import { renewPushSubscription } from '@/lib/push';
import { trans } from 'laravel-vue-i18n';
import { toast } from 'vue-sonner';
import { Workbox } from 'workbox-window';

// The app never reloads by itself, so a tab left open for days would not otherwise hear of a deploy.
export const UPDATE_CHECK_INTERVAL_MS = 60 * 60 * 1000;

const UPDATE_TOAST = 'app-update';

/**
 * Installs the service worker and offers a waiting new version to the user: the switch reloads the tab, so it
 * happens when they say so, not under a half-filled form. Once installed, a push subscription to an older key pair
 * is renewed.
 */
export function registerServiceWorker(): void {
    if (!('serviceWorker' in navigator)) {
        return;
    }

    const workbox = new Workbox('/sw.js');
    // Activation is shared by all tabs. Permission to reload belongs to this tab alone.
    let update: 'idle' | 'waiting' | 'accepted' | 'active' | 'reloading' = 'idle';

    function reload(): void {
        update = 'reloading';
        window.location.reload();
    }

    function accept(): void {
        if (update === 'active') {
            reload();
        } else if (update === 'waiting') {
            update = 'accepted';
            workbox.messageSkipWaiting();
        }
    }

    workbox.addEventListener('waiting', () => {
        if (update !== 'accepted' && update !== 'reloading') {
            update = 'waiting';
            offerUpdate(accept);
        }
    });
    workbox.addEventListener('controlling', (event) => {
        if (update === 'accepted') {
            reload();
        } else if (update === 'waiting') {
            update = 'active';
        } else if (update === 'idle' && event.isUpdate) {
            // Another tab can activate the update before Workbox reports it waiting here.
            update = 'active';
            offerUpdate(accept);
        }
    });

    void workbox.register().then((registration) => {
        if (registration !== undefined) {
            setInterval(() => void registration.update(), UPDATE_CHECK_INTERVAL_MS);
            void renewPushSubscription(registration);
        }
    });
}

/**
 * The development server has no service worker, but one left by a local production build would keep answering
 * for the origin; it is removed so the two do not mix.
 */
export function removeServiceWorker(): void {
    if (!('serviceWorker' in navigator)) {
        return;
    }

    void navigator.serviceWorker.getRegistrations().then((registrations) => {
        for (const registration of registrations) {
            void registration.unregister();
        }
    });
}

/** One offer however many versions came to wait: a later one takes the place of the one on screen. */
function offerUpdate(accept: () => void): void {
    toast(trans('app.new_version_ready'), {
        id: UPDATE_TOAST,
        duration: Infinity,
        action: { label: trans('app.reload_new_version'), onClick: accept },
    });
}
