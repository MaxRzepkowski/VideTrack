<script setup lang="ts">
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { formatShortDay, formatShortReleaseDate, localDateTimeInput } from '@/lib/format';
import { clockOffset, dateTimeInputOptions, type LocalTimeInput } from '@/lib/localTime';
import { TONE_LOOK, type ActionTone, type WhenMode } from '@/lib/watchedModal';
import type { DatePrecision } from '@/types/generated';
import type { LucideIcon } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ChevronDown } from '@lucide/vue';
import { computed, useId } from 'vue';

/**
 * The dialog's one action, in the colour of its kind of write. A write that
 * happens on a day (a play, a drop) splits the button: its right side picks
 * when — now, the release date, a moment of your own, which opens a field
 * under the button, or a day you no longer remember.
 */
const props = defineProps<{
    label: string;
    icon: LucideIcon;
    tone: ActionTone;
    /** The write is dated, so the button offers when. */
    dated: boolean;
    releaseDate: string | null;
    /** How far the release date is known: a year alone reads as the year. */
    releasePrecision?: DatePrecision;
    /** A playable without a release date cannot be dated to it. */
    releaseUnavailable: boolean;
    /** The date of the entry the write corrects or turns into another, offered to keep. */
    recordedAt?: string | null;
    /** Nothing to write yet: the date or the count is missing. When stays pickable. */
    disabled: boolean;
}>();

const mode = defineModel<WhenMode>('mode', { required: true });
const date = defineModel<LocalTimeInput>('date', { required: true });
const local = computed({
    get: () => date.value.local,
    set: (value: string) => (date.value = { local: value }),
});
const occurrence = computed({
    get: () => date.value.occurrence ?? '',
    set: (value: string) => (date.value = { local: local.value, occurrence: value }),
});
const instants = computed(() => dateTimeInputOptions(local.value));
const invalid = computed(() => local.value !== '' && instants.value.length === 0);
const occurrences = computed(() =>
    instants.value.map((instant, index) => {
        const offset = clockOffset(instant);

        return {
            value: instant.toISOString(),
            future: instant.getTime() > Date.now(),
            label: index === 0 ? trans('media.first_occurrence', { offset }) : trans('media.second_occurrence', { offset }),
        };
    }),
);

defineEmits<{ act: [] }>();

const fieldId = useId();

/** When, as short as the button's side has room for. */
const when = computed(() => {
    if (mode.value === 'recorded' && props.recordedAt) {
        return formatShortDay(new Date(props.recordedAt));
    }

    if (mode.value === 'release') {
        return props.releaseDate ? formatShortReleaseDate(props.releaseDate, props.releasePrecision) : trans('common.release_date');
    }

    if (mode.value === 'custom') {
        // Read as the wall time of the account's zone, as the write reads it.
        const picked = instants.value[0];

        return picked ? formatShortDay(picked) : trans('media.specific_date');
    }

    return mode.value === 'unknown' ? trans('media.i_dont_remember') : trans('media.now');
});

const options = computed(() => [
    { value: 'now' as const, label: trans('media.now'), disabled: false },
    { value: 'release' as const, label: trans('common.release_date'), disabled: props.releaseUnavailable },
    { value: 'custom' as const, label: trans('media.specific_date'), disabled: false },
    ...(props.recordedAt ? [{ value: 'recorded' as const, label: trans('media.original_date'), disabled: false }] : []),
    { value: 'unknown' as const, label: trans('media.i_dont_remember'), disabled: false },
]);
</script>

<template>
    <div class="flex flex-col gap-3">
        <!-- The pill clips its corners, so its two controls draw the focus ring
             inside themselves, in the colour of their own text. -->
        <div class="flex h-12 overflow-hidden rounded-[10px]" :class="TONE_LOOK[tone].fill">
            <button
                type="button"
                :disabled="disabled"
                class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 px-4 text-base font-semibold transition-opacity duration-150 hover:opacity-90 focus-visible:-outline-offset-2 focus-visible:outline-current disabled:cursor-default disabled:opacity-40"
                :class="dated ? '' : 'justify-center'"
                @click="$emit('act')"
            >
                <component :is="icon" class="size-5 shrink-0" :stroke-width="2.4" />
                <span class="truncate">{{ label }}</span>
            </button>
            <template v-if="dated">
                <span class="my-auto h-6 w-px shrink-0 bg-current opacity-60" aria-hidden="true" />
                <DropdownMenu>
                    <DropdownMenuTrigger
                        :aria-label="trans('media.change_the_date')"
                        class="flex shrink-0 cursor-pointer items-center gap-1 pr-3 pl-3.5 text-base font-semibold transition-opacity duration-150 hover:opacity-90 focus-visible:-outline-offset-2 focus-visible:outline-current"
                    >
                        {{ when }}
                        <ChevronDown class="size-4.5" :stroke-width="2.4" />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="border-line-strong bg-surface text-ink w-52 rounded-xl p-1.5">
                        <DropdownMenuItem
                            v-for="option in options"
                            :key="option.value"
                            :disabled="option.disabled"
                            class="focus:bg-surface-overlay rounded-lg px-3 py-2 text-base"
                            :class="mode === option.value ? 'text-ink font-semibold' : 'text-ink-secondary'"
                            @select="mode = option.value"
                        >
                            {{ option.label }}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </template>
        </div>

        <!-- A moment of your own: the field the right side opened. -->
        <label
            v-if="dated && mode === 'custom'"
            :for="fieldId"
            class="border-line-strong bg-surface-raised focus-within:border-brand-soft focus-within:ring-brand-soft flex h-13 items-center gap-2 rounded-[10px] border pr-3.5 pl-4 focus-within:ring-1"
        >
            <!-- On a phone the field alone fills the line; the label stays for screen readers. -->
            <span class="text-ink-muted min-w-0 flex-1 text-[15px] max-sm:sr-only">{{ trans('media.date_and_time') }}</span>
            <input
                :id="fieldId"
                v-model="local"
                :aria-invalid="invalid"
                :aria-describedby="invalid ? fieldId + '-error' : undefined"
                type="datetime-local"
                :max="localDateTimeInput()"
                class="text-ink min-w-0 bg-transparent text-right text-lg font-semibold [color-scheme:dark] focus:outline-none max-sm:flex-1 max-sm:text-left"
            />
        </label>
        <template v-if="dated && mode === 'custom'">
            <p v-if="invalid" :id="fieldId + '-error'" role="alert" class="text-danger text-sm">
                {{ trans('media.invalid_local_time') }}
            </p>
            <label v-else-if="instants.length > 1" class="text-ink-secondary flex flex-col gap-2 text-sm">
                {{ trans('media.repeated_local_time') }}
                <select v-model="occurrence" class="border-line-strong bg-surface-raised text-ink h-12 rounded-[10px] border px-3 text-base">
                    <option disabled value="">{{ trans('media.choose_occurrence') }}</option>
                    <option v-for="choice in occurrences" :key="choice.value" :value="choice.value" :disabled="choice.future">
                        {{ choice.label }}
                    </option>
                </select>
            </label>
        </template>
    </div>
</template>
