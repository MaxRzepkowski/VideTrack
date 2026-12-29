import NotificationDetails from '@/pages/NotificationDetails.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { mediaSummary, notificationEntry, useMediaTypes } from '@/test/factories';
import { appLayoutStub } from '@/test/stubs';
import type { NotificationEntry } from '@/types/notifications';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it } from 'vitest';

const removed = notificationEntry({
    event: 'titles_removed',
    title: '2 titles from your library are no longer available at their data source',
    detail: ['Dune', 'Arrival'],
    subject: '2 titles from your library are no longer available',
    label: '',
    facts: ['Dune', 'Arrival'],
    href: '/notifications.show/n1',
    imagePath: null,
});

function details(notification: NotificationEntry, available: boolean[]) {
    return mount(NotificationDetails, {
        props: {
            notification,
            items: available.map((isAvailable, index) => ({
                media: isAvailable ? mediaSummary({ ref: String(index) }) : null,
                available: isAvailable,
            })),
        },
        global: {
            stubs: { AppLayout: appLayoutStub, MediaGrid: { template: '<div class="grid"><slot /></div>' }, MediaCard: true },
        },
    });
}

describe('NotificationDetails', () => {
    beforeEach(() => useMediaTypes());

    it('heads the page with what the server wrote and counts the titles deleted since', () => {
        const wrapper = details(removed, [true, false]);

        expect(wrapper.find('h1').text()).toBe(removed.title);
        expect(wrapper.find('nav a[href="/notifications.index"]').text()).toBe('Notifications');
        expect(wrapper.findAll('media-card-stub')).toHaveLength(1);
        expect(wrapper.text()).toContain('1 of them has been deleted');
    });

    it('leads to the archive only from titles gone from their source', () => {
        expect(details(removed, [true]).text()).toContain('All archived titles in your library');
        expect(details({ ...removed, event: 'collection_new_item' }, [true]).text()).not.toContain('All archived titles in your library');
    });

    it('says what became of the titles of a collection gone from its source', () => {
        const sentence = 'Its titles stay. You no longer follow the collection';

        expect(details({ ...removed, event: 'collection_removed' }, [true]).text()).toContain(sentence);
        expect(details(removed, [true]).text()).not.toContain(sentence);
    });

    it("shows an episode as the history does: its show's name under it, its code in the corner", () => {
        const episode = mediaSummary({ type: 'episode', ref: '10:1:2', number: 2, extra: { seasonNumber: 1, showTitle: 'Crystal Lake' } });
        const wrapper = mount(NotificationDetails, {
            props: { notification: { ...removed, event: 'episode_aired' }, items: [{ media: episode, available: true }] },
            global: {
                stubs: {
                    AppLayout: appLayoutStub,
                    MediaGrid: { template: '<div class="grid"><slot /></div>' },
                    MediaCard: true,
                },
            },
        });
        const card = wrapper.findComponent({ name: 'MediaCard' });

        expect(card.props('subtitle')).toBe('Crystal Lake');
        expect(card.props('cornerBadge')).toBe('S01E02');
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const wrapper = mount(NotificationDetails, {
            props: {
                notification: removed,
                items: [
                    { media: mediaSummary({ ref: '1', title: 'Dune', posterPath: '/dune.jpg' }), available: true },
                    { media: mediaSummary({ ref: '2', title: 'Arrival' }), available: true },
                    { media: null, available: false },
                ],
            },
            global: { stubs: { AppLayout: appLayoutStub } },
        });

        await expectAccessible(wrapper);
    });
});
