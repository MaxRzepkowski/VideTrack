import type { Directive } from 'vue';

/**
 * Takes the cursor when the field appears. The `autofocus` attribute only
 * counts on a full page load, and the sign-in pages are often reached by a
 * visit from a link.
 */
export const vAutofocus: Directive<HTMLElement> = {
    mounted: (el) => el.focus(),
};
