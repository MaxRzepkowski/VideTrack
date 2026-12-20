import { focusContent, pageFocus } from '@/lib/pageFocus';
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
