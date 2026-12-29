import { onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue';

/**
 * Whether a clamped block of text runs past its clamp, so it needs a "Show
 * more". Measured on mount, again once the webfont is in (the fallback font's
 * narrower metrics can hide the overflow), and whenever the block changes size:
 * a narrowed window clamps a text that used to fit, a widened one frees it.
 * An open text cannot overflow, so while it is open the answer it had when
 * clamped stands.
 */
export function useClampOverflow(element: Ref<HTMLElement | null>, clamped: () => boolean): Ref<boolean> {
    const overflows = ref(false);
    let observer: ResizeObserver | null = null;

    function measure(): void {
        const el = element.value;

        if (!el) return;
        const limited = clamped();
        if (limited) overflows.value = el.scrollHeight > el.clientHeight + 1;

        // A CSS line clamp clips the painting but leaves links in the tab order.
        // A link wrapping onto a hidden line is still usable on its visible line.
        const links = el.querySelectorAll('a');
        if (!links.length) return;
        const bottom = el.getBoundingClientRect().bottom;
        for (const link of links) {
            link.inert = limited && overflows.value && !Array.from(link.getClientRects()).some((rect) => rect.width > 0 && rect.top < bottom);
        }
    }

    watch(clamped, measure, { flush: 'post' });

    onMounted(() => {
        measure();
        void document.fonts?.ready.then(measure);

        if (element.value) {
            observer = new ResizeObserver(measure);
            observer.observe(element.value);
        }
    });

    onBeforeUnmount(() => observer?.disconnect());

    return overflows;
}
