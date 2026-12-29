import PageHeading from '@/components/PageHeading.vue';
import { useConfirmHost } from '@/composables/useConfirm';
import ArchivedTitles from '@/pages/media/ArchivedTitles.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, screen } from '@/test/dom';
import { mediaSummary, useMediaTypes, userState } from '@/test/factories';
import { setPageProps } from '@/test/page';
import { appLayoutStub } from '@/test/stubs';
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

beforeEach(() => useMediaTypes());

const episode = mediaSummary({
    type: 'episode',
    title: 'The Crossing',
    number: 2,
    ref: 'archived-7',
    extra: { seasonNumber: 1, showTitle: 'The Sea', removedFromShow: '10' },
});
const choices = {
    'show:10': [
        { id: 23, ref: '10:0:2', title: 'The Crossing', season: 0, number: 2 },
        { id: 27, ref: '10:1:3', title: 'A new day', season: 1, number: 3 },
    ],
};

function archive(suggestedId: number | null) {
    const parts = [{ media: episode, goneAt: '2026-09-01T10:00:00Z', suggestedId }];
    return mount(ArchivedTitles, { props: { titles: [], parts, choices }, global: { stubs: { AppLayout: appLayoutStub } } });
}

describe('ArchivedTitles', () => {
    it('never offers an episode move on a season or without destinations for the right show', async () => {
        const season = mediaSummary({ type: 'season', title: 'Season four', ref: 'archived-9', extra: { removedFromShow: '10' } });
        const parts = [{ media: season, goneAt: null, suggestedId: null }];
        const wrapper = mount(ArchivedTitles, { props: { titles: [], parts, choices }, global: { stubs: { AppLayout: appLayoutStub } } });
        expect(wrapper.text()).toContain('Season four');
        expect(wrapper.text()).not.toContain('Move history to…');
        await wrapper.setProps({ parts: [{ media: episode, goneAt: null, suggestedId: null }], choices: { 'show:11': choices['show:10'] } });
        expect(wrapper.text()).toContain('The Crossing');
        expect(wrapper.text()).not.toContain('Move history to…');
        wrapper.unmount();
    });

    it('preselects the suggestion, allows another choice and asks before moving', async () => {
        const wrapper = archive(23);
        expect(wrapper.text()).toContain('Archived episodes and seasons');
        expect(wrapper.text()).not.toContain('Nothing in your library');
        expect(wrapper.text()).toContain('The Sea');
        await buttonNamed(wrapper, 'Move history to…').trigger('click');
        await flushPromises();
        const select = screen().get('select');
        expect(select.element.value).toBe('23');
        expect(screen().text()).toContain('Suggested match');
        await select.setValue('27');
        expect(screen().text()).not.toContain('Suggested match');
        await screen().get('form').trigger('submit');
        const { pending, answer } = useConfirmHost();
        expect(pending.value?.title).toContain('S01E02 – The Crossing');
        expect(pending.value?.title).toContain('S01E03 – A new day');
        answer(false);
        await flushPromises();
        expect(screen().get('select').element.value).toBe('27');
        wrapper.unmount();
    });

    it('requires an explicit choice without a suggestion', async () => {
        const wrapper = archive(null);
        await buttonNamed(wrapper, 'Move history to…').trigger('click');
        await flushPromises();
        expect(buttonNamed(screen(), 'Move history').element.disabled).toBe(true);
        await screen().get('select').setValue('23');
        expect(buttonNamed(screen(), 'Move history').element.disabled).toBe(false);
        wrapper.unmount();
    });

    it('says under its heading why these titles are here, also when there are none', () => {
        const wrapper = mount(ArchivedTitles, { props: { titles: [], parts: [], choices: {} }, global: { stubs: { AppLayout: appLayoutStub } } });

        expect(wrapper.find('h1').text()).toBe('Archived titles');
        expect(wrapper.findComponent(PageHeading).text()).toContain('Their data source no longer has these titles.');
        expect(wrapper.text()).toContain('Nothing in your library is archived');
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        setPageProps({ userStates: { 'movie:603': userState({ watched: true, plays: 1, rating: 8, favorite: true }) } });
        const titles = [
            {
                media: mediaSummary({ ref: '603', title: 'The Matrix', year: 1999, posterPath: '/matrix.jpg' }),
                goneAt: '2026-09-01T10:00:00Z',
                suggestedId: null,
            },
            { media: mediaSummary({ type: 'show', ref: '1399', title: 'Lost Show', year: 2004 }), goneAt: null, suggestedId: null },
        ];

        await expectAccessible(mount(ArchivedTitles, { props: { titles, parts: [], choices: {} }, global: { stubs: { AppLayout: appLayoutStub } } }));
    });
});

it('separates withdrawn issues from television and links to the comic without offering a transfer', async () => {
    const media = mediaSummary({
        type: 'issue',
        ref: '10:123',
        title: 'The Signal',
        provider: 'comicvine',
        extra: { issueNumber: '500A', showTitle: 'The Coast', removedFromShow: '10' },
    });
    const issue = { media, goneAt: '2026-09-01T10:00:00Z', suggestedId: null };
    const wrapper = mount(ArchivedTitles, { props: { titles: [], parts: [issue], choices }, global: { stubs: { AppLayout: appLayoutStub } } });
    expect(wrapper.text()).toContain('Archived issues');
    expect(wrapper.text()).not.toContain('Archived episodes and seasons');
    expect(wrapper.text()).not.toContain('Move history to');
    expect(wrapper.text()).toContain('#500A');
    expect(wrapper.text()).toContain('The Coast');
    expect(wrapper.get('a[href="/title.details/comic/10"]').text()).toContain('The Signal');
    await wrapper.setProps({ parts: [issue, { ...issue, media: episode }] });
    expect(wrapper.text()).toContain('Archived episodes and seasons');
    expect(wrapper.text()).toContain('Archived issues');
    wrapper.unmount();
});
