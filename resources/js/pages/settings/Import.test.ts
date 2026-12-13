import Import from '@/pages/settings/Import.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { credentialField } from '@/test/factories';
import { answerWith, sent } from '@/test/http';
import { settingsPageStubs } from '@/test/stubs';
import type { ImportManifest, ImportSourceDef } from '@/types/generated';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/http', () => import('@/test/http'));

/** The export as the server reads it, unless a test answers otherwise. */
let answer: ImportManifest;

beforeEach(() => answerWith(() => new Response(JSON.stringify(answer), { status: 200 })));

const source: ImportSourceDef = {
    code: 'tvtime',
    label: 'TV Time',
    description: '',
    inputKind: 'file',
    accept: '.zip',
    credentials: [],
    notes: [],
};

function manifest(preselected: [boolean, boolean, boolean]): ImportManifest {
    return {
        valid: true,
        error: null,
        categories: [
            { key: 'first', label: 'First', count: 3, preselected: preselected[0] },
            { key: 'second', label: 'Second', count: 1, preselected: preselected[1] },
            { key: 'empty', label: 'Empty', count: 0, preselected: preselected[2] },
        ],
        lists: [],
        supportsSelection: true,
    };
}

const STUBS = { ...settingsPageStubs };

const mountImport = (sources: ImportSourceDef[] = [source], selected: string | null = null) =>
    mount(Import, { props: { sources, maxFileMegabytes: 100, selected }, global: { stubs: STUBS } });

async function analyzed(preselected: [boolean, boolean, boolean], sources: ImportSourceDef[] = [source]) {
    answer = manifest(preselected);

    const wrapper = mountImport(sources);

    await chooseFile(wrapper);

    return wrapper;
}

async function chooseFile(wrapper: VueWrapper): Promise<void> {
    const file = new File(['x'], 'export.zip');
    // As a browser tags it, so the form keeps the file itself rather than a reactive copy.
    Object.defineProperty(file, Symbol.toStringTag, { value: 'File' });
    const input = wrapper.find('input[type="file"]');
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true });
    await input.trigger('change');
    await flushPromises();
}

const startButton = (wrapper: VueWrapper) => wrapper.find('button[type="submit"]');

const ticked = (wrapper: Awaited<ReturnType<typeof analyzed>>) =>
    wrapper
        .findAll('label')
        .filter((label) => label.find('[role="checkbox"]').exists())
        .map((label) => [label.find('span.text-ink').text(), label.find('[role="checkbox"]').attributes('data-state')]);

describe('Import', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        answer = { ...manifest([true, false, true]), lists: [{ id: 'l1', name: 'Rainy days', itemCount: 4, isPublic: false }] };
        const noted: ImportSourceDef = {
            ...source,
            notes: [
                { text: 'Make a key:', url: 'https://example.com/keys/new?scope=read', linkText: 'New key' },
                { text: 'Get your export at', url: 'https://example.com/export?go=now', linkText: null },
            ],
        };
        const signedIn: ImportSourceDef = {
            ...source,
            code: 'serializd',
            label: 'Serializd',
            inputKind: 'credentials',
            credentials: [credentialField({ key: 'username', label: 'Username', type: 'text' })],
        };
        const wrapper = mountImport([noted, signedIn]);

        await chooseFile(wrapper);

        await expectAccessible(wrapper);
    });

    it('ticks every category with something in it, as most exports want', async () => {
        const wrapper = await analyzed([true, true, true]);

        expect(ticked(wrapper)).toEqual([
            ['First', 'checked'],
            ['Second', 'checked'],
            ['Empty', 'unchecked'],
        ]);
        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeUndefined();
    });

    it('leaves a category for the user to tick when the source asks', async () => {
        const wrapper = await analyzed([true, false, true]);

        expect(ticked(wrapper)).toEqual([
            ['First', 'checked'],
            ['Second', 'unchecked'],
            ['Empty', 'unchecked'],
        ]);
    });

    it('ticks nothing when the user has to pick, and starts nothing until they do', async () => {
        const wrapper = await analyzed([false, false, false]);

        expect(ticked(wrapper)).toEqual([
            ['First', 'unchecked'],
            ['Second', 'unchecked'],
            ['Empty', 'unchecked'],
        ]);
        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeDefined();
    });

    it('opens on the source a trip to a service came back to', () => {
        const other: ImportSourceDef = { ...source, code: 'letterboxd', label: 'Letterboxd', description: 'Films you logged on Letterboxd.' };
        expect(mountImport([source, other], 'letterboxd').text()).toContain('Films you logged on Letterboxd.');
        expect(mountImport([source, other]).text()).not.toContain('Films you logged on Letterboxd.');
    });

    it('sends service accounts that report as they go to Integrations', () => {
        const link = mountImport()
            .findAll('a')
            .find((candidate) => candidate.text() === 'Go to Integrations');

        expect(link?.attributes('href')).toBe('/settings.integrations.index');
    });

    it('names a setup link by its text when it has one, else by its address', () => {
        const noted: ImportSourceDef = {
            ...source,
            notes: [
                { text: 'Make a key:', url: 'https://example.com/keys/new?scope=read', linkText: 'New key' },
                { text: 'Get your export at', url: 'https://example.com/export?go=now', linkText: null },
            ],
        };
        const links = mountImport([noted], 'tvtime').findAll('a[target="_blank"]');

        expect(links.map((link) => [link.text(), link.attributes('href')])).toEqual([
            ['New key', 'https://example.com/keys/new?scope=read'],
            ['example.com/export?go=now', 'https://example.com/export?go=now'],
        ]);
    });
});

describe('reading the export', () => {
    it('says the file is too large when the server will not take it', async () => {
        answerWith(() => new Response(null, { status: 413 }));

        const wrapper = await analyzed([true, true, true]);

        expect(wrapper.text()).toContain('The file is too large.');
        expect(startButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it("gives the server's own word for a file it refused", async () => {
        answerWith(() => new Response(JSON.stringify({ errors: { file: ['This is not a ZIP archive.'] } }), { status: 422 }));

        expect((await analyzed([true, true, true])).text()).toContain('This is not a ZIP archive.');
    });

    it('says the file could not be read when the request itself failed', async () => {
        answerWith(() => Promise.reject(new TypeError('Failed to fetch')));

        expect((await analyzed([true, true, true])).text()).toContain('The file could not be read. Try again.');
    });

    it("says why a readable file is not this source's export, and starts nothing", async () => {
        answer = { ...manifest([true, true, true]), valid: false, error: 'This is a Letterboxd export, not a TV Time one.' };
        const wrapper = mountImport([source]);

        await chooseFile(wrapper);

        expect(wrapper.text()).toContain('This is a Letterboxd export, not a TV Time one.');
        expect(startButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('reads the same file again for another source, and drops an answer that came for the one before', async () => {
        const other: ImportSourceDef = { ...source, code: 'trakt', label: 'Trakt' };
        let late: (response: Response) => void = () => undefined;
        answerWith(() => new Promise((resolve) => (late = resolve)));
        const wrapper = mountImport([source, other]);
        await chooseFile(wrapper);
        const forTvTime = late;

        answerWith(() => new Response(JSON.stringify(manifest([false, false, false])), { status: 200 }));
        await wrapper.find('input[value="trakt"]').setValue(true);
        await flushPromises();
        forTvTime(new Response(JSON.stringify(manifest([true, true, true])), { status: 200 }));
        await flushPromises();

        expect(sent.map((request) => request.url)).toEqual(['/settings.import.analyze/tvtime', '/settings.import.analyze/trakt']);
        expect(ticked(wrapper)).toEqual([
            ['First', 'unchecked'],
            ['Second', 'unchecked'],
            ['Empty', 'unchecked'],
        ]);
    });
});

describe('a file swapped while the first is read', () => {
    it("keeps the first file's late failure and end off the second", async () => {
        const answers: ((outcome: Response | Error) => void)[] = [];
        answerWith(
            () => new Promise((resolve, reject) => answers.push((outcome) => (outcome instanceof Error ? reject(outcome) : resolve(outcome)))),
        );
        const wrapper = mountImport();
        await chooseFile(wrapper);
        await chooseFile(wrapper);

        answers[0]?.(new TypeError('Failed to fetch'));
        await flushPromises();
        expect(wrapper.text()).not.toContain('The file could not be read.');
        expect(wrapper.text()).toContain('Reading the export');

        answers[1]?.(new Response(JSON.stringify(manifest([true, false, false])), { status: 200 }));
        await flushPromises();
        expect(wrapper.text()).not.toContain('Reading the export');
        expect(ticked(wrapper)[0]).toEqual(['First', 'checked']);
    });
});

describe('starting the import', () => {
    it('sends the categories with something ticked and the lists the user picked, and no credentials', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);
        answer = { ...manifest([true, false, true]), lists: [{ id: 'l1', name: 'Rainy days', itemCount: 4, isPublic: false }] };
        const wrapper = mountImport([source]);
        await chooseFile(wrapper);

        const rainy = wrapper.findAll('label').find((label) => label.text().includes('Rainy days'));
        await rainy?.find('[role="checkbox"]').trigger('click');
        await wrapper.find('form').trigger('submit');

        expect(post).toHaveBeenCalledWith(
            '/settings.import.store',
            expect.objectContaining({ source: 'tvtime', categories: ['first'], list_ids: ['l1'], credentials: {} }),
            expect.anything(),
        );
    });

    it('waits for every field of a source signed in with credentials, then sends them without a file', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);
        const signedIn: ImportSourceDef = {
            ...source,
            code: 'serializd',
            label: 'Serializd',
            inputKind: 'credentials',
            credentials: [
                credentialField({ key: 'username', label: 'Username', type: 'text' }),
                credentialField({ key: 'reviews', label: 'Reviews too', type: 'checkbox', required: false }),
            ],
        };
        const wrapper = mountImport([signedIn]);

        expect(startButton(wrapper).attributes('disabled')).toBeDefined();

        await wrapper.find('#credential-username').setValue('alex');

        expect(startButton(wrapper).attributes('disabled')).toBeUndefined();

        await wrapper.find('form').trigger('submit');

        expect(post).toHaveBeenCalledWith(
            '/settings.import.store',
            expect.objectContaining({ source: 'serializd', file: null, credentials: { username: 'alex' } }),
            expect.anything(),
        );
    });

    it('starts with an optional field left empty, once the required one is filled', async () => {
        const ownServer: ImportSourceDef = {
            ...source,
            code: 'selfhosted',
            label: 'Self-hosted',
            inputKind: 'credentials',
            credentials: [
                credentialField({ key: 'token', label: 'Token', type: 'text', secret: true }),
                credentialField({ key: 'url', label: 'Your own server', optional: true, required: false }),
            ],
        };
        const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);
        const wrapper = mountImport([ownServer]);

        expect(startButton(wrapper).attributes('disabled')).toBeDefined();

        await wrapper.find('#credential-token').setValue('token-of-alex');

        expect(startButton(wrapper).attributes('disabled')).toBeUndefined();

        await wrapper.find('form').trigger('submit');

        expect(post).toHaveBeenCalledWith(
            '/settings.import.store',
            expect.objectContaining({ source: 'selfhosted', credentials: { token: 'token-of-alex' } }),
            expect.anything(),
        );
    });
});
