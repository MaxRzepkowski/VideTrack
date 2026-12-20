import { onBeforeUnmount, watch, type Ref } from 'vue';

/**
 * Escape closes a box opened by focus (a hover preview, a chart's tip) while
 * the focus stays on what opened it: the box holds no focus of its own, so it
 * cannot hear the key itself. Listens only while the box is open.
 */
export function useEscapeCloses(open: Ref<boolean>, close: () => void): void {
    const onKey = (event: KeyboardEvent): void => {
        if (event.key === 'Escape') {
            close();
        }
    };

    const stop = (): void => document.removeEventListener('keydown', onKey);

    watch(
        open,
        (isOpen) => {
            stop();

            if (isOpen) {
                document.addEventListener('keydown', onKey);
            }
        },
        { immediate: true },
    );

    onBeforeUnmount(stop);
}
