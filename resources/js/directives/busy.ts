import type { Directive } from 'vue';

/**
 * A plain button whose work is under way: it reads and answers as off
 * (`aria-disabled`, `aria-busy`; a click or a submit does nothing) but keeps
 * the cursor where it is. `disabled` would drop the focus of whoever just
 * pressed it to the top of the page. `Button` takes it as its `busy` prop.
 */
function mark(el: HTMLElement, busy: boolean): void {
    if (busy) {
        el.setAttribute('aria-disabled', 'true');
        el.setAttribute('aria-busy', 'true');
    } else {
        el.removeAttribute('aria-disabled');
        el.removeAttribute('aria-busy');
    }
}

// Ahead of the button's own handler: listeners on the element itself run
// capturing ones first.
function block(event: Event): void {
    if ((event.currentTarget as HTMLElement).getAttribute('aria-busy') === 'true') {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}

export const vBusy: Directive<HTMLElement, boolean> = {
    mounted(el, { value }) {
        mark(el, value);
        el.addEventListener('click', block, { capture: true });
    },
    updated: (el, { value }) => mark(el, value),
    beforeUnmount: (el) => el.removeEventListener('click', block, { capture: true }),
};
