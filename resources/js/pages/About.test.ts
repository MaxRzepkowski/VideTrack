import About from '@/pages/About.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { setPageProps } from '@/test/page';
import { appLayoutStub } from '@/test/stubs';
import type { UpdateNotice } from '@/types/generated';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => setPageProps({}));

function about(
    sourceUrl = 'https://github.com/example/fork',
    stubs: Record<string, unknown> = { SectionHeading: true },
    update: UpdateNotice | null = null,
) {
    setPageProps({ version: '1.2.3', sourceUrl });

    return mount(About, {
        props: {
            dataSources: [
                {
                    name: 'Example Data',
                    url: 'https://data.example.com',
                    logo: null,
                    logoWidth: null,
                    logoHeight: null,
                    notices: ['Data under :license.'],
                    licenseName: 'CC0',
                    licenseUrl: 'https://creativecommons.org/publicdomain/zero/1.0/',
                },
            ],
            update,
        },
        global: { stubs: { AppLayout: appLayoutStub, Head: true, ...stubs } },
    });
}

describe('the about page', () => {
    it('links the source code the instance runs, as the AGPL asks', () => {
        const link = about()
            .findAll('a')
            .find((anchor) => anchor.text() === 'Source code');

        expect(link?.attributes('href')).toBe('https://github.com/example/fork');
    });

    it('shows the version and links a credit to its licence', () => {
        const page = about();

        expect(page.text()).toContain('Version 1.2.3');
        expect(
            page
                .findAll('a')
                .find((anchor) => anchor.text() === 'CC0')
                ?.attributes('href'),
        ).toBe('https://creativecommons.org/publicdomain/zero/1.0/');
    });

    it('links a newer release under the version, and says nothing when there is none', () => {
        const page = about(undefined, undefined, { version: '1.3.0', url: 'https://github.com/example/fork/releases/tag/v1.3.0' });

        expect(page.find('a[href="https://github.com/example/fork/releases/tag/v1.3.0"]').text()).toBe('Version 1.3.0 is available');
        expect(about().text()).not.toContain('is available');
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        await expectAccessible(about('https://github.com/example/fork', {}));
    });
});
