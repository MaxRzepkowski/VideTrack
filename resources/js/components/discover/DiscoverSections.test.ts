import DiscoverSections from '@/components/discover/DiscoverSections.vue';
import { mediaSummary, useMediaTypes } from '@/test/factories';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

function headings(type: string): string[] {
    const wrapper = mount(DiscoverSections, {
        props: { type, trending: [], popular: [mediaSummary({ type })], upcoming: [mediaSummary({ type })] },
        global: { stubs: { MediaCard: true } },
    });

    return wrapper.findAll('h2').map((heading) => heading.text());
}

describe('DiscoverSections', () => {
    it("calls what is still to come by the type's own name, and leaves out an empty section", () => {
        expect(headings('show')).toEqual(['Popular', 'On the air']);
        expect(headings('movie')).toEqual(['Popular', 'Upcoming']);
    });
});
