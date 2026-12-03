import About from '@/pages/settings/About.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { userPreferences } from '@/test/factories';
import { answerWith, sent } from '@/test/http';
import { setPageProps } from '@/test/page';
import { settingsPageStubs } from '@/test/stubs';
import type { VersionStatus } from '@/types/generated';
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

beforeEach(() =>
    setPageProps({
        sourceUrl: 'https://github.com/example/fork',
        auth: { user: { id: 1, name: 'Alex', username: 'alex', preferences: userPreferences(), is_admin: true } },
    }),
);

const RELEASE = 'https://github.com/example/fork/releases/tag/v1.3.0';

function status(state: VersionStatus['state'], fields: Partial<VersionStatus> = {}): VersionStatus {
    return { version: '1.2.3', state, latest: null, url: null, checkedAt: null, ...fields };
}

function about(versionStatus: VersionStatus = status('up-to-date', { checkedAt: '2026-10-10T10:30:00+00:00' })) {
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
            versionStatus,
        },
        global: { stubs: settingsPageStubs },
    });
}

const linkTo = (wrapper: ReturnType<typeof about>, href: string) => wrapper.find(`a[href="${href}"]`);

describe('the About tab', () => {
    it('links the source code the instance runs, as the AGPL asks, and a credit to its licence', () => {
        const page = about();

        expect(linkTo(page, 'https://github.com/example/fork').attributes('rel')).toBe('noopener');
        expect(linkTo(page, 'https://creativecommons.org/publicdomain/zero/1.0/').text()).toBe('CC0');
    });

    it('says what it remembers without asking again', async () => {
        const page = about(status('behind', { latest: '1.3.0', url: RELEASE }));
        await flushPromises();

        expect(page.text()).toContain('Version 1.2.3');
        expect(page.text()).toContain('Version 1.3.0 is available');
        expect(linkTo(page, RELEASE).text()).toBe('What’s new');
        expect(sent).toEqual([]);
    });

    it('asks for the newest release when it knows nothing fresh, and says what came back', async () => {
        answerWith(() => new Response(JSON.stringify({ data: status('behind', { latest: '1.3.0', url: RELEASE }) })));
        const page = about(status('unchecked'));

        expect(page.text()).toContain('Checking for updates…');
        await flushPromises();

        expect(sent).toEqual([{ url: '/settings.about.check-for-updates', method: 'POST', body: undefined }]);
        expect(linkTo(page, RELEASE).text()).toBe('What’s new');
        expect(page.text()).not.toContain('Checking for updates…');
    });

    it('reads a request that failed as a failed check', async () => {
        answerWith(() => new Response('', { status: 500 }));
        const page = about(status('unchecked'));
        await flushPromises();

        expect(page.text()).toContain('Could not check for updates');
    });

    it('tells an account that is not the admin who to ask, without the release link', async () => {
        setPageProps({ auth: { user: { id: 2, name: 'Sam', username: 'sam', preferences: userPreferences(), is_admin: false } } });
        const page = about(status('behind', { latest: '1.3.0', url: RELEASE }));

        expect(page.text()).toContain('Version 1.3.0 is available');
        expect(page.text()).toContain('Contact your administrator');
        expect(linkTo(page, RELEASE).exists()).toBe(false);
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        await expectAccessible(about());
    });
});
