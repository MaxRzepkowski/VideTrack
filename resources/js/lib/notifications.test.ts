import { clickTarget, eventLook, markAllRead, markRead, notificationAge, notificationDays } from '@/lib/notifications';
import { notificationEntry } from '@/test/factories';
import { BookImage } from '@lucide/vue';
import { describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';

const sent: { url: string; method: string }[] = [];

let answer = (): Promise<Response> => Promise.resolve(new Response(null, { status: 204 }));

vi.mock('@/lib/http', async (actual) => ({
    ...(await actual<typeof import('@/lib/http')>()),
    jsonFetch: (url: string, { method = 'GET' }: { method?: string } = {}) => {
        sent.push({ url, method });

        return answer();
    },
}));

const click = (init: MouseEventInit, type = 'click') => new MouseEvent(type, init);

describe('clickTarget', () => {
    it('opens a plain click here, a modified or middle one elsewhere, the right button nowhere', () => {
        expect(clickTarget(click({ button: 0 }))).toBe('here');
        expect(clickTarget(click({ button: 0, ctrlKey: true }))).toBe('elsewhere');
        expect(clickTarget(click({ button: 0, metaKey: true }))).toBe('elsewhere');
        expect(clickTarget(click({ button: 1 }, 'auxclick'))).toBe('elsewhere');
        expect(clickTarget(click({ button: 2 }, 'auxclick'))).toBe('none');
    });
});

describe('markRead', () => {
    it('marks an unread notification read and leaves a read one alone', async () => {
        await markRead({ id: 'n1', readAt: null });
        await markRead({ id: 'n2', readAt: '2026-10-10T12:00:00Z' });

        expect(sent).toEqual([{ url: '/ui.notifications.read/n1', method: 'PATCH' }]);
    });
});

const entry = (id: string, createdAt: string) => notificationEntry({ id, createdAt });

describe('notificationDays', () => {
    it('groups by the day they came, naming today and yesterday and dating the rest', () => {
        const days = notificationDays([
            entry('a', '2026-10-10T09:00:00Z'),
            entry('b', '2026-10-10T07:00:00Z'),
            entry('c', '2026-10-09T20:00:00Z'),
            entry('d', '2026-10-02T20:00:00Z'),
        ]);

        expect(days.map((day) => [day.heading, day.items.map((item) => item.id)])).toEqual([
            ['Today', ['a', 'b']],
            ['Yesterday', ['c']],
            ['October 2', ['d']],
        ]);
    });
});

describe('notificationAge', () => {
    it('counts today in minutes or hours, and dates an older one', () => {
        expect(notificationAge('2026-10-10T11:55:00Z')).toBe('5m');
        expect(notificationAge('2026-10-10T10:00:00Z')).toBe('2h');
        expect(notificationAge('2026-10-02T10:00:00Z')).toBe('Oct 2');
    });
});

describe('eventLook', () => {
    it('marks a new issue with the comic glyph and the same release colour as a new episode', () => {
        expect(eventLook('issue_released').icon).toBe(BookImage);
        expect(eventLook('issue_released').labelClass).toBe(eventLook('episode_aired').labelClass);
    });

    it('reads what is out now in green, a moved date in blue, and an unknown event with the bell', () => {
        expect(eventLook('episode_aired').labelClass).toBe('text-event-out');
        expect(eventLook('date_changed').iconClass).toBe('text-event-dated');
        expect(eventLook(null).iconClass).toBe('text-ink-secondary');
    });

    it('marks moved episodes with a calendar of their own, in the releases blue', () => {
        expect(eventLook('episodes_moved').icon).not.toBe(eventLook('date_changed').icon);
        expect(eventLook('episodes_moved').iconClass).toBe('text-event-dated');
    });

    it('marks a renamed title with a pen of its own, quietly', () => {
        expect(eventLook('title_changed').icon).not.toBe(eventLook('show_status').icon);
        expect(eventLook('title_changed').labelClass).toBe('text-ink-secondary');
    });
});

describe('markAllRead', () => {
    it('says when marking everything read did not land, and answers whether it did', async () => {
        const error = vi.spyOn(toast, 'error').mockImplementation(() => 1);

        answer = () => Promise.resolve(new Response(null, { status: 204 }));
        expect(await markAllRead()).toBe(true);
        expect(error).not.toHaveBeenCalled();

        answer = () => Promise.resolve(new Response(null, { status: 500 }));
        expect(await markAllRead()).toBe(false);

        answer = () => Promise.reject(new TypeError('offline'));
        expect(await markAllRead()).toBe(false);

        expect(error).toHaveBeenCalledTimes(2);
        error.mockRestore();
        answer = () => Promise.resolve(new Response(null, { status: 204 }));
    });
});
