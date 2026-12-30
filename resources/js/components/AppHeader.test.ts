import AppHeader from '@/components/AppHeader.vue';
import type { JsonFetchOptions } from '@/lib/http';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { screen } from '@/test/dom';
import { notificationEntry } from '@/test/factories';
import { setPageProps } from '@/test/page';
import type { NotificationEntry } from '@/types/notifications';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const calls: { url: string; method: string }[] = [];
let recent: NotificationEntry[] = [];
// What the feed answers when the bell asks again.
let unreadOnServer = 0;

vi.mock('@/lib/http', () => ({
    jsonFetch: (url: string, { method = 'GET' }: JsonFetchOptions = {}) => {
        calls.push({ url, method });

        return Promise.resolve(new Response(JSON.stringify({ unread: unreadOnServer, recent }), { status: 200 }));
    },
}));

const Link = { props: ['href'], template: '<a :href="href"><slot /></a>' };
// The menus open in place, so what they hold is on the page to read.
const Inline = { template: '<div><slot /></div>' };

function header(unread: number) {
    setPageProps({ unreadNotifications: unread });

    return mount(AppHeader, {
        attachTo: document.body,
        global: {
            stubs: {
                Link,
                MainMenu: true,
                MenuDrawer: true,
                UserMenuContent: true,
                DropdownMenu: Inline,
                DropdownMenuTrigger: Inline,
                DropdownMenuContent: Inline,
            },
        },
    });
}

let mounted: VueWrapper | null = null;

beforeEach(() => {
    calls.length = 0;
    recent = [];
    unreadOnServer = 0;
});

/** Opens the desktop bell's panel, as a click on it does; the panel renders into the body. */
async function openBell(wrapper: VueWrapper): Promise<void> {
    await wrapper.get('button[aria-haspopup="dialog"][aria-label^="Notifications"]').trigger('click');
    await flushPromises();
}

// The windows render into the body, so the test that opened them takes them away.
afterEach(() => {
    mounted?.unmount();
    mounted = null;
});

describe('AppHeader', () => {
    it('keeps the home logo and mobile search independently focusable', () => {
        mounted = header(0);
        const home = mounted.get<HTMLAnchorElement>('a[href="/dashboard"]');
        const search = mounted.get<HTMLAnchorElement>('a[href="/search"][aria-label="Search"]');
        expect(home.get('img').attributes()).toMatchObject({ alt: 'VideTrack', width: '162', height: '27', loading: 'lazy' });
        home.element.focus();
        expect(document.activeElement).toBe(home.element);
        search.element.focus();
        expect(document.activeElement).toBe(search.element);
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        recent = [notificationEntry(), notificationEntry({ id: 'n2', readAt: '2026-10-09T10:00:00+00:00', imagePath: null })];
        setPageProps({ unreadNotifications: 1 });
        mounted = mount(AppHeader, { attachTo: document.body, global: { stubs: { Link } } });
        const wrapper = mounted;
        await flushPromises();

        await expectAccessible(wrapper);

        const bell = wrapper.get('[aria-haspopup="dialog"][aria-label="Notifications, 1 unread"]');

        await bell.trigger('click');
        await flushPromises();
        await expectAccessible(screen().get('[role="dialog"][aria-label="Notifications"]'));
        await bell.trigger('click');
        await flushPromises();

        await wrapper.get('button[aria-label^="Notifications"]:not([aria-haspopup])').trigger('click');
        await flushPromises();
        await expectAccessible(screen().get('[role="dialog"]'));
        await screen().get('[role="dialog"] button[aria-label="Close"]').trigger('click');
        await flushPromises();

        await wrapper.get('[aria-label="Account"]').trigger('keydown', { key: 'Enter' });
        await flushPromises();
        await expectAccessible(screen().get('[role="menu"]'));
    });

    it('leads both search controls, the box and the phone icon, to the search page', () => {
        const wrapper = header(0);
        const search = wrapper.findAll('a[href="/search"]');

        expect(search).toHaveLength(2);
        expect(search[0]!.text()).toContain('Search');
        expect(search[0]!.text()).toContain('Ctrl K');
        expect(search[1]!.attributes('aria-label')).toBe('Search');

        wrapper.unmount();
    });

    it('shows no count on the bell when nothing is unread', () => {
        const wrapper = header(0);

        const bells = wrapper.findAll('[aria-label="Notifications"]');

        expect(bells).toHaveLength(2);
        expect(bells.map((bell) => bell.text())).toEqual(['', '']);

        wrapper.unmount();
    });

    it('names how many are unread and marks them all read, then asks for the bell again', async () => {
        unreadOnServer = 3;
        const wrapper = header(3);

        // Both bells, the desktop's and the phone's, show how many and say it in their name.
        const bells = wrapper.findAll('[aria-label="Notifications, 3 unread"]');

        expect(bells).toHaveLength(2);
        expect(bells.map((bell) => bell.text())).toEqual(['3', '3']);

        await openBell(wrapper);
        calls.length = 0;
        // Both names are in the DOM, the phone's short one and the desktop's full one; CSS shows one of them.
        const markAll = screen()
            .findAll('button')
            .filter((button) => button.text().includes('Mark all as read'));

        expect(markAll).toHaveLength(1);
        await markAll.at(0)?.trigger('click');
        await flushPromises();

        expect(calls).toEqual([
            { url: '/ui.notifications.read-all', method: 'POST' },
            { url: '/notifications.feed', method: 'GET' },
        ]);

        wrapper.unmount();
    });

    it('offers nothing to mark when everything is read', async () => {
        recent = [notificationEntry({ readAt: '2026-10-09T10:00:00+00:00' })];
        const wrapper = header(0);

        // The phone's sheet holds the same panel as the desktop's popover.
        await wrapper.get('button[aria-label="Notifications"]:not([aria-haspopup])').trigger('click');
        await flushPromises();

        expect(screen().get('[role="dialog"]').text()).toContain('S02E05');
        expect(screen().text()).not.toContain('Mark all as read');

        wrapper.unmount();
    });
});
