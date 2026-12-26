import type { Directive } from 'vue';

/**
 * Takes the cursor when the field appears. The `autofocus` attribute only
 * counts on a full page load, and the sign-in pages are often reached by a
 * visit from a link. It is set all the same, as the mark of a field that asked
 * for the cursor (lib/pageFocus.ts). `v-autofocus="false"` leaves the cursor
 * where it is.
 */
export const vAutofocus: Directive<HTMLElement, boolean | undefined> = {
    mounted: (el, { value }) => {
        if (value === false) {
            return;
        }

        el.autofocus = true;
        el.focus();
    },
};
