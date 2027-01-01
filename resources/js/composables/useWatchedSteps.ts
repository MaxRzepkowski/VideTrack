import type { StatusChoice, WindowRow, WindowStep } from '@/lib/statusWindow';
import type { AttemptStatus } from '@/types/generated';
import { computed, nextTick, ref, useTemplateRef } from 'vue';

type Origin = WindowRow | StatusChoice | AttemptStatus | `play-${number}`;

/** The rows are recreated on Back, so keep their ids alongside the steps they opened. */
export function useWatchedSteps() {
    const body = useTemplateRef<HTMLElement>('stepBody');
    const backButton = useTemplateRef<HTMLButtonElement>('backButton');
    const steps = ref<{ step: WindowStep; from: Origin }[]>([]);
    const view = computed<WindowStep>(() => steps.value.at(-1)?.step ?? { name: 'main' });
    const isStep = computed(() => view.value.name !== 'main');

    async function focusStep(from?: Origin): Promise<void> {
        await nextTick();
        const root = body.value;
        const dialog = root?.closest('[role="dialog"]');

        if (!root || !dialog?.isConnected || (document.activeElement !== document.body && !dialog.contains(document.activeElement))) {
            return;
        }

        const previous = from && root.querySelector<HTMLElement>(`[data-status-row="${from}"]:not(:disabled)`);
        const target =
            previous ??
            root.querySelector<HTMLElement>('input[type="number"], [aria-current="true"]') ??
            root.querySelector<HTMLElement>('[data-status-row]:not(:disabled), button:not(:disabled)') ??
            backButton.value;
        target?.focus();
    }

    function show(step: WindowStep, from: Origin): void {
        steps.value.push({ step, from });
        void focusStep();
    }

    function back(): void {
        const last = steps.value.pop();
        if (last) {
            void focusStep(last.from);
        }
    }

    function resetSteps(): void {
        steps.value = [];
    }

    return { view, isStep, show, back, resetSteps };
}
