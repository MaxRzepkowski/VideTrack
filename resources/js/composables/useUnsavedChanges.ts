import { confirm } from '@/composables/useConfirm';
import { hold, leaveThen, release, type HistoryGuard } from '@/composables/useHistoryGuard';
import { trans } from 'laravel-vue-i18n';
import { effectScope, onBeforeUnmount, onMounted, reactive, watch, type EffectScope } from 'vue';

/*
 * One guard for every draft on the page: a page may hold several forms (one
 * per webhook endpoint), and leaving asks once whichever of them is dirty.
 * While any is dirty the page holds a history entry ({@see useHistoryGuard}),
 * so a link and Back both ask before the draft is lost.
 */
const drafts = reactive(new Set<() => boolean>());
let guarding: EffectScope | undefined;
// The user said leave on Back: the page the history goes back to may be
// another site's, and the browser must not ask a second time.
let leaving = false;

function askToLeave(): Promise<boolean> {
    return confirm({ message: trans('app.you_have_unsaved_changes_leave_this'), confirmLabel: trans('app.leave_page') });
}

const draftGuard: HistoryGuard = {
    // Back has already stepped off the draft's entry: leaving takes the step
    // that was asked for, staying puts the entry back.
    back: () => {
        void askToLeave().then((leave) => {
            if (leave) {
                leaving = true;
                leaveThen(() => window.history.back());
            } else if ([...drafts].some((isDirty) => isDirty())) {
                hold(draftGuard);
            }
        });
    },
    leave: askToLeave,
};

/** Protect draft settings from leaving the page: a link, Back, closing or reloading the tab. */
export function useUnsavedChanges(isDirty: () => boolean): void {
    let stopWatching: (() => void) | undefined;

    const beforeUnload = (event: BeforeUnloadEvent): void => {
        if (isDirty() && !leaving) {
            event.preventDefault();
            event.returnValue = '';
        }
    };

    onMounted(() => {
        drafts.add(isDirty);

        if (guarding === undefined) {
            guarding = effectScope(true);
            guarding.run(() =>
                watch(
                    () => [...drafts].some((draft) => draft()),
                    (dirty) => (dirty ? hold(draftGuard) : release(draftGuard)),
                    { immediate: true },
                ),
            );
        }

        // Only attach while dirty so clean settings pages remain eligible
        // for the browser's back/forward cache.
        stopWatching = watch(
            isDirty,
            (dirty) => {
                if (dirty) {
                    window.addEventListener('beforeunload', beforeUnload);
                } else {
                    window.removeEventListener('beforeunload', beforeUnload);
                }
            },
            { immediate: true, flush: 'sync' },
        );
    });

    onBeforeUnmount(() => {
        drafts.delete(isDirty);

        if (drafts.size === 0) {
            guarding?.stop();
            guarding = undefined;
            release(draftGuard);
            leaving = false;
        }

        stopWatching?.();
        window.removeEventListener('beforeunload', beforeUnload);
    });
}
