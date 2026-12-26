import { watch } from 'vue';

/** What the switch needs of its Inertia form. */
interface SwitchForm<K extends string> {
    defaults(field: K, value: boolean): unknown;
    resetAndClearErrors(field: K): unknown;
}

/**
 * Keeps a form's switch on what the server holds: a webhook its receiver has
 * closed, a channel turned off on another device. Without it the switch goes
 * on showing the old answer once the page has the new one.
 */
export function useFollowedSwitch<K extends string>(form: NoInfer<SwitchForm<K>>, field: K, saved: () => boolean): void {
    watch(saved, (value) => {
        form.defaults(field, value);
        // The errors too: new defaults alone do not make Inertia ask again
        // whether the form is dirty, a change to its errors does.
        form.resetAndClearErrors(field);
    });
}
