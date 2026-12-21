import { tooltip } from '@/lib/tooltip';
import type { VueWrapper } from '@vue/test-utils';

/**
 * A chart read from the keyboard: what the bubble says when the focus arrives
 * on its stop, after one step right, and once the focus has left.
 */
export async function walkChart(wrapper: VueWrapper): Promise<[unknown, unknown, unknown]> {
    const stop = wrapper.find('[role="group"][tabindex="0"]');

    (stop.element as HTMLElement).focus();
    const first = tooltip.value?.content ?? null;
    await stop.trigger('keydown', { key: 'ArrowRight' });
    const second = tooltip.value?.content ?? null;
    await stop.trigger('blur');

    return [first, second, tooltip.value?.content ?? null];
}
