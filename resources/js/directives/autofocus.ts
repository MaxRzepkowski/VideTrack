import type { Directive } from 'vue';

/**
 * Takes the cursor when the field appears. The `autofocus` attribute only
 * counts on a full page load, and the sign-in pages are often reached by a
 * visit from a link. It is set all the same, as the mark of a field that asked
 * for the cursor (lib/pageFocus.ts).
 */
export const vAutofocus: Directive<HTMLElement> = {
    mounted: (el) => {
        el.autofocus = true;
        el.focus();
    },
};
