import { cursorAfterRemoval } from '@/lib/removalFocus';
import { afterEach, describe, expect, it } from 'vitest';

function list(count: number): void {
    document.body.innerHTML = `<h1 tabindex="-1">Notifications</h1>${Array.from({ length: count }, (_, i) => `<div data-row><a href="#${i}">Row ${i}</a><button>Delete ${i}</button></div>`).join('')}`;
}

/** The row with this number and its delete button, as the page has them. */
function row(number: number): { row: HTMLElement; button: HTMLElement } {
    const found = [...document.querySelectorAll<HTMLElement>('[data-row]')].find((candidate) => candidate.textContent?.includes(`Row ${number}`));
    const button = found?.querySelector('button');

    if (!found || !button) {
        throw new Error(`No row ${number}.`);
    }

    return { row: found, button };
}

const link = (row: Element) => row.querySelector<HTMLElement>('a');
const heading = () => document.querySelector<HTMLElement>('h1');

afterEach(() => (document.body.innerHTML = ''));

describe('cursorAfterRemoval', () => {
    it('goes to the next row, or the one before when the last went', () => {
        list(3);
        const first = row(0);
        const afterFirst = cursorAfterRemoval(first.button, '[data-row]', link, heading);
        first.row.remove();
        afterFirst();
        expect(document.activeElement?.textContent).toBe('Row 1');

        const last = row(2);
        const afterLast = cursorAfterRemoval(last.button, '[data-row]', link, heading);
        last.row.remove();
        afterLast();
        expect(document.activeElement?.textContent).toBe('Row 1');
    });

    it('goes to the fallback when no row is left', () => {
        list(1);
        const only = row(0);
        const after = cursorAfterRemoval(only.button, '[data-row]', link, heading);
        only.row.remove();
        after();

        expect(document.activeElement?.textContent).toBe('Notifications');
    });
});
