import { hasProgress, parseDecimal, positionText, progressFromInput, progressToInput } from '@/lib/progress';
import { fieldAmount, type WindowStep } from '@/lib/statusWindow';
import type { UserMediaState } from '@/types/generated';
import type { MediaSummary } from '@/types/media';
import { computed, ref, watch } from 'vue';

/** The count field of the status window: what it starts from in each step, and what it says. */
export function useStepAmount(view: () => WindowStep, media: () => MediaSummary | null, state: () => UserMediaState | null) {
    // Holds the INPUT unit (hours / pages), converted on submit; a number once
    // edited (type="number" inputs auto-apply .number).
    const amount = ref<string | number>('');

    const withProgress = computed(() => {
        const current = media();

        return current !== null && hasProgress(current);
    });

    const position = computed(() => {
        const current = media();

        return current && positionText(current);
    });

    /** Each step fills the field from its own source ({@see fieldAmount}). */
    function fillAmount(): void {
        const current = media();
        const shown = state();

        if (current && shown && hasProgress(current)) {
            amount.value = progressToInput(current, fieldAmount(view(), current, shown));
        }
    }

    watch(view, fillAmount);

    /** The session field adds a game's hours; every other count overwrites. */
    const adding = computed(() => view().name === 'main' && !position.value);

    /** What the field holds as a count; null for nothing. */
    const entered = computed(() => {
        const current = media();

        return current && withProgress.value ? progressFromInput(current, amount.value) : null;
    });

    /** What the field logs, where zero is a real position (back to the start) but no session to add; null for nothing. */
    const counted = computed(() => (!adding.value && parseDecimal(amount.value) === 0 ? 0 : entered.value));

    return { amount, withProgress, position, adding, entered, counted, fillAmount };
}
