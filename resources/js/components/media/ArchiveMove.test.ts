import ArchiveMove from '@/components/media/ArchiveMove.vue';
import { useConfirmHost } from '@/composables/useConfirm';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, screen } from '@/test/dom';
import { mediaSummary } from '@/test/factories';
import { flushPromises, mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';

const movePartHistory = vi.hoisted(() => vi.fn());
vi.mock('@/composables/useMediaActions', () => ({ useMediaActions: () => ({ movePartHistory }) }));

const media = mediaSummary({ type: 'episode', number: 7, ref: 'archived-2', extra: { seasonNumber: 1 } });
const target = { id: 8, ref: '10:0:1', season: 0, number: 1, title: 'The Shore' };

async function openMove() {
    const wrapper = mount(ArchiveMove, {
        props: { part: { media, goneAt: null, suggestedId: target.id }, choices: [target] },
        attachTo: document.body,
    });
    await buttonNamed(wrapper, 'Move history to…').trigger('click');
    await flushPromises();
    return wrapper;
}

it('has nothing axe finds wrong in the destination picker', { timeout: AXE_TIMEOUT }, async () => {
    const wrapper = await openMove();
    await expectAccessible(screen().get('[role="dialog"]'));
    wrapper.unmount();
});

it('cannot submit a selection that disappeared on refresh', async () => {
    const wrapper = await openMove();
    await wrapper.setProps({ choices: [] });
    expect(buttonNamed(screen(), 'Move history').element.disabled).toBe(true);
    await screen().get('form').trigger('submit');
    expect(useConfirmHost().pending.value).toBeNull();
    expect(movePartHistory).not.toHaveBeenCalled();
    wrapper.unmount();
});

it('writes only after confirmation and closes only on success', async () => {
    const wrapper = await openMove();
    const { answer } = useConfirmHost();
    movePartHistory.mockResolvedValueOnce(false).mockResolvedValueOnce(true);
    await screen().get('form').trigger('submit');
    expect(movePartHistory).not.toHaveBeenCalled();
    answer(true);
    await flushPromises();
    expect(movePartHistory).toHaveBeenCalledWith(media, target);
    await screen().get('form').trigger('submit');
    answer(true);
    await flushPromises();
    expect(screen().find('[role="dialog"]').exists()).toBe(false);
    wrapper.unmount();
});
