import { focusContent, pageFocus, startPage } from '@/lib/pageFocus';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

describe('pageFocus', () => {
    it('starts a new page at its main content, and leaves a visit on the same page alone', () => {
        const focusMain = vi.fn();
        const visited = pageFocus('/history', focusMain);

        visited('/history?page=2');
        visited('http://localhost/history?from=2024-01-01');
        expect(focusMain).not.toHaveBeenCalled();

        visited('/movie/603');
        expect(focusMain).toHaveBeenCalledTimes(1);

        visited('/movie/603?tab=cast');
        expect(focusMain).toHaveBeenCalledTimes(1);
    });
});

describe('focusContent', () => {
    it("puts the cursor at the page's main content without scrolling", () => {
        document.body.innerHTML = '<main id="content" tabindex="-1"></main>';
        const main = document.getElementById('content') as HTMLElement;
        const focus = vi.spyOn(main, 'focus');

        focusContent();

        expect(focus).toHaveBeenCalledWith({ preventScroll: true });
        expect(document.activeElement).toBe(main);
        document.body.innerHTML = '';
    });
});

describe('startPage', () => {
    const open = (field: string) => mount({ template: `<main id="content" tabindex="-1">${field}</main>` }, { attachTo: document.body });

    it('leaves the cursor in a field that takes it as the page opens', () => {
        const page = open('<input v-autofocus />');

        startPage();

        expect(document.activeElement).toBe(page.get('input').element);
        page.unmount();
    });

    it('starts at the content when no field asked for the cursor, wherever it was left', () => {
        const page = open('<input />');
        page.get('input').element.focus();

        startPage();

        expect(document.activeElement).toBe(page.element);
        page.unmount();
    });
});
