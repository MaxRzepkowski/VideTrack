import { leavePush } from '@/lib/push';
import { signOut } from '@/lib/signOut';
import { router } from '@inertiajs/vue3';
import { afterEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/lib/push', () => ({ leavePush: vi.fn() }));

afterEach(() => {
    vi.restoreAllMocks();
});

describe('signOut', () => {
    it('hands the server the address of the subscription this browser dropped', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);
        vi.mocked(leavePush).mockResolvedValue('https://push.example.com/here');

        await signOut();

        expect(post).toHaveBeenCalledWith('/logout', { endpoint: 'https://push.example.com/here' });
    });

    it('signs out without push, and when leaving push breaks', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);
        vi.mocked(leavePush).mockResolvedValue(null);

        await signOut();
        expect(post).toHaveBeenLastCalledWith('/logout', {});

        vi.mocked(leavePush).mockRejectedValue(new DOMException('Broken', 'InvalidStateError'));

        await expect(signOut()).rejects.toThrow('Broken');
        expect(post).toHaveBeenCalledTimes(2);
        expect(post).toHaveBeenLastCalledWith('/logout', {});
    });
});
