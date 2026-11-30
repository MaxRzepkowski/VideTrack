import Export from '@/pages/settings/Export.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { settingsPageStubs } from '@/test/stubs';
import type { ExportShelf } from '@/types/generated';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

type Format = { code: string; label: string; shelf: ExportShelf };

const formats: Format[] = [
    { code: 'videtrack', label: 'Download JSON', shelf: 'backup' },
    { code: 'history', label: 'History', shelf: 'spreadsheet' },
    { code: 'lists', label: 'Lists', shelf: 'spreadsheet' },
    { code: 'letterboxd', label: 'Letterboxd', shelf: 'service' },
];

function page(offered: Format[], nightlyBackupAt: string | null = null) {
    return mount(Export, {
        props: {
            formats: offered,
            nightlyBackupAt,
        },
        global: { stubs: { ...settingsPageStubs } },
    });
}

const downloads = (wrapper: ReturnType<typeof page>) =>
    wrapper
        .findAll('a')
        .map((link) => [link.text(), link.attributes('href')])
        .filter(([, href]) => href?.startsWith('/settings.export.'));

describe('Export', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        await expectAccessible(page(formats));
    });

    it('offers every format the server registered, each on its shelf and in its order', () => {
        const wrapper = page(formats);

        expect(downloads(wrapper)).toEqual([
            ['Download JSON', '/settings.export.download/videtrack'],
            ['History', '/settings.export.download/history'],
            ['Lists', '/settings.export.download/lists'],
            ['Letterboxd', '/settings.export.download/letterboxd'],
        ]);
        expect(wrapper.text()).toContain('Other services');
    });

    it('leaves out a shelf with nothing on it', () => {
        const wrapper = page(formats.filter((format) => format.shelf !== 'service'));

        expect(wrapper.text()).not.toContain('Other services');
        expect(downloads(wrapper)).toHaveLength(3);
    });

    it('offers the nightly copy and says when it was made, once the instance has made one', () => {
        expect(downloads(page(formats))).not.toContainEqual(['Download the nightly copy', '/settings.export.nightly-backup']);

        const wrapper = page(formats, '2026-10-10T03:00:00+00:00');

        expect(downloads(wrapper)).toContainEqual(['Download the nightly copy', '/settings.export.nightly-backup']);
        expect(wrapper.text()).toContain('The instance also backs your account up every night; the last copy is from Oct 10, 2026');
    });
});
