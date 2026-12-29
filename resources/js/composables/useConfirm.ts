import { readonly, shallowRef } from 'vue';

export interface ConfirmRequest {
    /** Short heading; when omitted the message itself heads the dialog. */
    title?: string;
    /** What happens, in one or two sentences. */
    message: string;
    /** The verb on the button that goes ahead, e.g. "Delete". */
    confirmLabel: string;
}

interface PendingConfirm extends ConfirmRequest {
    declineLabel?: string;
    resolve: (confirmed: boolean | null) => void;
}

// One dialog for the whole app: ConfirmDialog in the app layout renders
// whatever is pending here.
const pending = shallowRef<PendingConfirm | null>(null);

/**
 * Ask before an action that cannot be undone. Resolves true when the user
 * goes ahead, false when they cancel or dismiss the dialog.
 */
export function confirm(request: ConfirmRequest): Promise<boolean> {
    return choose(request).then((answer) => answer === true);
}

/** A distinct dismissal lets a two-way choice cancel without writing either answer. */
export function choose(request: ConfirmRequest & { declineLabel?: string }): Promise<boolean | null> {
    pending.value?.resolve(null);

    return new Promise((resolve) => {
        pending.value = { ...request, resolve };
    });
}

/** For the dialog host only: the open request and how to answer it. */
export function useConfirmHost() {
    function answer(confirmed: boolean | null): void {
        const current = pending.value;

        if (current === null) {
            return;
        }

        pending.value = null;
        current.resolve(confirmed);
    }

    return { pending: readonly(pending), answer };
}

/** The page is changing: an open question is answered "no", it belonged to the page left. */
export function dismissConfirm(): void {
    useConfirmHost().answer(null);
}
