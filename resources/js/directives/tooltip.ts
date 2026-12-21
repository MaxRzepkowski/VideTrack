import { hideTooltip, hideTooltipOf, leaveTooltip, showTooltip, showTooltipImmediately, tooltipText, type TooltipContent } from '@/lib/tooltip';
import type { Directive } from 'vue';

/**
 * Each element's hint as text of its own, in a hidden holder at the end of the
 * page: its `aria-describedby` points at a node that is always there. The
 * bubble comes only after a hover delay, and a description pointing at it
 * would point at nothing until then.
 */
const descriptions = new WeakMap<HTMLElement, HTMLElement>();
let described = 0;

function describe(el: HTMLElement, text: string): void {
    let node = descriptions.get(el);

    if (node === undefined) {
        node = document.createElement('span');
        node.id = `tooltip-text-${++described}`;
        holder().append(node);
        descriptions.set(el, node);
    }

    node.textContent = text;
    el.setAttribute('aria-describedby', node.id);
}

function undescribe(el: HTMLElement): void {
    descriptions.get(el)?.remove();
    descriptions.delete(el);
    el.removeAttribute('aria-describedby');
}

function holder(): HTMLElement {
    const found = document.getElementById('tooltip-texts');

    if (found !== null) {
        return found;
    }

    const made = document.createElement('div');
    made.id = 'tooltip-texts';
    made.hidden = true;
    document.body.append(made);

    return made;
}

const labels = new WeakMap<HTMLElement, TooltipContent>();

/** Elements whose `aria-label` we wrote ourselves, so we may rewrite it. */
const named = new WeakSet<HTMLElement>();

/** Bare elements we made a picture of (`role="img"`), so we may take the picture back. */
const pictured = new WeakSet<HTMLElement>();

/** Elements that are controls by themselves, and so already have a role a name belongs to. */
const CONTROLS = 'a[href], button, input, select, textarea, summary, [tabindex]';

/** Elements that show their bubble only while their text is cut short (`v-tooltip.truncated`). */
const whenCut = new WeakSet<HTMLElement>();

/**
 * Whether an element's bubble says something its text does not already show:
 * any hint does; a `truncated` one only while its text is cut short.
 */
function adds(el: HTMLElement): boolean {
    return !whenCut.has(el) || el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 1;
}

function open(event: Event): void {
    const el = event.currentTarget as HTMLElement;
    const content = labels.get(el);

    // Measured when the bubble would open, after the hover delay, not on entry.
    if (content !== undefined) {
        showTooltip(el, content, () => adds(el));
    }
}

function onPointerEnter(event: Event): void {
    // Touch has no hover: a tap is the action, and a bubble would only cover
    // whatever the tap just opened.
    if (event instanceof PointerEvent && event.pointerType === 'touch') {
        return;
    }

    open(event);
}

function onFocus(event: Event): void {
    // Keyboard focus only. Focus landing on a button because it was clicked,
    // or because a dialog closed, must not pop a bubble.
    if ((event.currentTarget as HTMLElement).matches(':focus-visible')) {
        open(event);
    }
}

function onPointerLeave(event: Event): void {
    // A touch pointer leaves immediately after a tap. Closing here would make
    // a tap-enabled progress hint disappear in the same gesture that opened it.
    if (event instanceof PointerEvent && event.pointerType === 'touch') {
        return;
    }

    leaveTooltip();
}

function close(): void {
    hideTooltip();
}

function onClick(event: Event): void {
    const el = event.currentTarget as HTMLElement;

    // Taps open the tooltip only below the `xs` breakpoint, read from the very token the layout uses.
    const xs = getComputedStyle(document.documentElement).getPropertyValue('--breakpoint-xs').trim() || '30rem';

    if (!el.hasAttribute('data-tooltip-tap') || !window.matchMedia(`(width < ${xs})`).matches) {
        return;
    }

    const content = labels.get(el);

    if (content !== undefined && adds(el)) {
        showTooltipImmediately(el, content);
    }
}

/** Whether an element carries a hint (a chart's mark with nothing in it has none). */
export function hasTooltip(el: Element): boolean {
    return labels.has(el as HTMLElement);
}

/**
 * Opens an element's hint at once for a keyboard pointing at it without
 * focusing it: a chart's mark under its cursor, a card's title while the
 * card's link holds the focus. A `truncated` hint opens only while its text is cut.
 */
export function openTooltipOf(el: Element): void {
    const content = labels.get(el as HTMLElement);

    if (content !== undefined && adds(el as HTMLElement)) {
        showTooltipImmediately(el as HTMLElement, content);
    }
}

const events: [string, EventListener][] = [
    ['pointerenter', onPointerEnter],
    ['pointerleave', onPointerLeave],
    ['pointerdown', close],
    ['click', onClick],
    ['focus', onFocus],
    ['blur', close],
];

/**
 * Wires the label into the accessibility tree, without saying it twice:
 * an icon-only control has no name of its own, so the tooltip text becomes
 * its `aria-label`; a control that is already named the same way needs
 * nothing; anything else gets the hint as its description.
 */
function label(el: HTMLElement, text: string): void {
    const own = named.has(el) ? null : el.getAttribute('aria-label');
    const visible = (el.textContent ?? '').trim();

    if (own === null && visible === '' && !el.hasAttribute('aria-labelledby')) {
        el.setAttribute('aria-label', text);
        named.add(el);

        // A bare element (a glyph in a `div`) may not carry a name, and a
        // reader would skip it; named, it is a picture of what the hint says.
        if (!el.hasAttribute('role') && !el.matches(CONTROLS)) {
            el.setAttribute('role', 'img');
            pictured.add(el);
        }

        undescribe(el);

        return;
    }

    if (named.has(el)) {
        el.setAttribute('aria-label', text);

        return;
    }

    // Already said out loud — by the element's own name, or by text it renders
    // (an `sr-only` label counts). A description repeating it is noise, and so
    // is a line of it the name opens with (a bubble with where a title stands
    // above the action the button is named by, or the bare action of a button
    // named by the action and the title it acts on).
    const rest = text
        .split('\n')
        .filter((line) => own === null || !own.startsWith(line.trim()))
        .join('\n');

    if (rest === '' || visible.includes(text)) {
        undescribe(el);

        return;
    }

    describe(el, rest);
}

function sync(el: HTMLElement, value: TooltipContent | null | undefined): void {
    const content = typeof value === 'string' ? value.trim() : (value ?? []);
    const text = tooltipText(content);

    if (text === '') {
        labels.delete(el);
        undescribe(el);

        // A picture with nothing to say is a bare element again, which may not carry a name.
        if (pictured.has(el)) {
            el.removeAttribute('role');
            el.removeAttribute('aria-label');
            pictured.delete(el);
            named.delete(el);
        }

        return;
    }

    labels.set(el, content);
    label(el, text);
}

/**
 * `v-tooltip="label"` on any element — button, link, truncated text. The value
 * is a sentence, or label/value rows for a table of numbers. A falsy value
 * disables it, so a conditional hint is just a ternary. `v-tooltip.truncated`
 * on text that may be cut short (a long title) shows the full text only while
 * it is cut: a title shown whole needs no bubble repeating it.
 */
export const vTooltip: Directive<HTMLElement, TooltipContent | null | undefined, 'truncated'> = {
    mounted(el, binding) {
        events.forEach(([name, handler]) => el.addEventListener(name, handler));

        // Modifiers are written into the template: an element keeps the ones it was born with.
        if (binding.modifiers.truncated === true) {
            whenCut.add(el);
        }

        sync(el, binding.value);
    },
    updated(el, binding) {
        sync(el, binding.value);
    },
    beforeUnmount(el) {
        events.forEach(([name, handler]) => el.removeEventListener(name, handler));
        labels.delete(el);
        undescribe(el);
        hideTooltipOf(el);
    },
};

declare module 'vue' {
    interface GlobalDirectives {
        vTooltip: typeof vTooltip;
    }
}
