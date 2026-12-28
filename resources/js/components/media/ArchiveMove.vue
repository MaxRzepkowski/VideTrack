<script setup lang="ts">
import AppModal from '@/components/modal/AppModal.vue';
import { confirm } from '@/composables/useConfirm';
import { useMediaActions } from '@/composables/useMediaActions';
import { leafCode } from '@/lib/badges';
import { episodeCode } from '@/lib/format';
import { SELECT_CLASS } from '@/lib/ui';
import type { ArchivedTitle, EpisodeChoice } from '@/types/generated';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';

const props = defineProps<{ part: ArchivedTitle; choices: EpisodeChoice[] }>();
const { movePartHistory } = useMediaActions();
const open = ref(false);
const saving = ref(false);
const selected = ref<number | null>(null);
const destination = computed(() => props.choices.find((choice) => choice.id === selected.value));
const source = computed(() => `${leafCode(props.part.media)} – ${props.part.media.title}`);

function choose(): void {
    selected.value = props.part.suggestedId;
    open.value = true;
}

function label(episode: EpisodeChoice): string {
    return `${episodeCode(episode.season, episode.number)} – ${episode.title}`;
}

async function move(): Promise<void> {
    const target = destination.value;
    if (!target || saving.value) {
        return;
    }

    const accepted = await confirm({
        title: trans('media.move_history_question', { from: source.value, to: label(target) }),
        message: trans('media.move_history_explanation'),
        confirmLabel: trans('media.move_history'),
    });
    if (!accepted) {
        return;
    }

    saving.value = true;
    try {
        if (await movePartHistory(props.part.media, target)) {
            open.value = false;
        }
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <button type="button" class="text-brand-soft hover:text-ink mt-1 min-h-11 w-full cursor-pointer text-sm font-semibold" @click="choose">
        {{ trans('media.move_history_to') }}
    </button>
    <AppModal v-if="open" v-model:open="open" :title="trans('media.move_history_to')">
        <template #meta>
            <span class="text-ink-muted">{{ source }}</span>
        </template>
        <form class="flex flex-col gap-4 px-5 pb-5" @submit.prevent="move">
            <label>
                <span class="text-ink-secondary mb-2 block text-sm font-semibold">{{ trans('media.choose_episode') }}</span>
                <select v-model="selected" :class="SELECT_CLASS" class="w-full" :disabled="saving">
                    <option :value="null" disabled>{{ trans('media.choose_episode') }}</option>
                    <option v-for="choice in choices" :key="choice.id" :value="choice.id">{{ label(choice) }}</option>
                </select>
            </label>
            <p v-if="destination && destination.id === part.suggestedId" class="text-ink-muted text-sm">{{ trans('media.suggested_episode') }}</p>
            <button
                type="submit"
                class="bg-brand text-on-accent min-h-11 cursor-pointer rounded-lg px-4 font-semibold disabled:cursor-default disabled:opacity-50"
                :disabled="!destination || saving"
            >
                {{ trans('media.move_history') }}
            </button>
        </form>
    </AppModal>
</template>
