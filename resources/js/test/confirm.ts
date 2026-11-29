import type { ConfirmRequest } from '@/composables/useConfirm';
import { vi } from 'vitest';

/**
 * A stand-in for `@/composables/useConfirm`, whose dialog lives in the app
 * layout no component test mounts: `vi.mock('@/composables/useConfirm', () => import('@/test/confirm'))`.
 * The user goes ahead unless a test answers otherwise (`answerConfirm.mockResolvedValueOnce(false)`);
 * what was asked is in `answerConfirm.mock.calls`.
 */
export const answerConfirm = vi.fn<(request: ConfirmRequest) => Promise<boolean>>(() => Promise.resolve(true));

export function confirm(request: ConfirmRequest): Promise<boolean> {
    return answerConfirm(request);
}
