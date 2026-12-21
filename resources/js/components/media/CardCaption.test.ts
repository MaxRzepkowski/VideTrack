import CardCaption from '@/components/media/CardCaption.vue';
import { hideTooltip, tooltip } from '@/lib/tooltip';
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';

const TITLE = 'The Lord of the Rings: The Fellowship of the Ring';

/** The title as the browser would lay it out: cut short, or whole. */
function laidOut(cut: boolean): void {
    vi.spyOn(HTMLElement.prototype, 'scrollWidth', 'get').mockReturnValue(cut ? 400 : 100);
    vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(100);
}

function caption() {
    return mount(CardCaption, { props: { title: TITLE, href: '/movie/120' }, attachTo: document.body });
}

afterEach(() => {
    hideTooltip();
    vi.restoreAllMocks();
    document.body.innerHTML = '';
});

describe('CardCaption', () => {
    it('shows a title cut short in full while the keyboard is on the card, and lets it go after', async () => {
        laidOut(true);
        const wrapper = caption();
        const link = wrapper.find('a');

        (link.element as HTMLElement).focus();
        expect(tooltip.value?.content).toBe(TITLE);

        await link.trigger('blur');
        expect(tooltip.value).toBeNull();
    });

    it('shows nothing over a title shown whole', () => {
        laidOut(false);

        (caption().find('a').element as HTMLElement).focus();

        expect(tooltip.value).toBeNull();
    });
});
