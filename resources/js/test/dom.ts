import { DOMWrapper, type VueWrapper } from '@vue/test-utils';

/** The whole document: a dialog renders through a portal, outside the component that opened it. */
export const screen = (): DOMWrapper<Element> => new DOMWrapper(document.body);

/**
 * The button whose text is exactly `text`. A missing one fails the test by
 * name, so a renamed button cannot leave a click that silently did nothing.
 */
export function buttonNamed(root: VueWrapper | DOMWrapper<Element>, text: string): DOMWrapper<HTMLButtonElement> {
    const buttons = root.findAll('button');
    const found = buttons.find((candidate) => candidate.text() === text);

    if (found === undefined) {
        throw new Error(`No button "${text}" among: ${buttons.map((candidate) => `"${candidate.text()}"`).join(', ')}`);
    }

    return found;
}

/** What every button on the page says, for asserting what is offered and what is not. */
export const buttonTexts = (root: VueWrapper | DOMWrapper<Element>): string[] => root.findAll('button').map((button) => button.text());

/** Opens a toolbar's filter panel the way a user gets to it: its button, named with the count of active filters. */
export async function openFilters(root: VueWrapper): Promise<void> {
    const toggle = root.findAll('button').find((button) => button.text().startsWith('Filters'));

    if (toggle === undefined) {
        throw new Error('No filter button on the page.');
    }

    await toggle.trigger('click');
}

/** The `index`-th control named `label` (a step button on one card of many), failing the test by name when it is not there. */
export function nthLabelled(root: VueWrapper | DOMWrapper<Element>, label: string, index: number): DOMWrapper<Element> {
    const found = root.findAll(`[aria-label="${label}"]`).at(index);

    if (found === undefined) {
        throw new Error(`No "${label}" at position ${index}.`);
    }

    return found;
}

/** The form control under the label whose caption is `caption` (a select, a date, a box), failing the test by name when there is none. */
export function fieldLabelled(root: VueWrapper | DOMWrapper<Element>, caption: string): DOMWrapper<Element> {
    const label = root.findAll('label').find((candidate) => candidate.find('span').exists() && candidate.find('span').text() === caption);

    if (label === undefined) {
        throw new Error(`No field labelled "${caption}".`);
    }

    return label.find('select, input');
}
