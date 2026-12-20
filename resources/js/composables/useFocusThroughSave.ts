import { nextTick, watch } from 'vue';

/**
 * A form whose fields go off while it saves (`fieldset :disabled`) drops the
 * cursor to the top of the page. The field it stood in takes it back once the
 * save is over, if nothing else took it meanwhile.
 */
export function useFocusThroughSave(processing: () => boolean): void {
    let held: HTMLElement | null = null;

    watch(processing, (saving) => {
        if (saving) {
            held = document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null;

            return;
        }

        const field = held;
        held = null;

        void nextTick(() => {
            if (field?.isConnected && (document.activeElement === null || document.activeElement === document.body)) {
                field.focus();
            }
        });
    });
}
