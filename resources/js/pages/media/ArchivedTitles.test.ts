import ArchivedTitles from '@/pages/media/ArchivedTitles.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { setPageProps } from '@/test/page';
import { appLayoutStub } from '@/test/stubs';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, it } from 'vitest';

beforeEach(() => useMediaTypes());

describe('ArchivedTitles', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        setPageProps({ userStates: { 'movie:603': userState({ watched: true, plays: 1, rating: 8, favorite: true }) } });
        const titles = [
            { media: mediaSummary({ ref: '603', title: 'The Matrix', year: 1999, posterPath: '/matrix.jpg' }), goneAt: '2026-09-01T10:00:00Z' },
            { media: mediaSummary({ type: 'show', ref: '1399', title: 'Lost Show', year: 2004 }), goneAt: null },
        ];

        await expectAccessible(mount(ArchivedTitles, { props: { titles }, global: { stubs: { AppLayout: appLayoutStub } } }));
    });
});
