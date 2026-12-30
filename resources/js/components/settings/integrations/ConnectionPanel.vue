<script setup lang="ts">
import LiveMessage from '@/components/LiveMessage.vue';
import CredentialFields from '@/components/settings/CredentialFields.vue';
import ConnectedAccount from '@/components/settings/integrations/ConnectedAccount.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { isLostAnswer } from '@/lib/failures';
import { jsonFetch } from '@/lib/http';
import { deviceCodeNotice } from '@/lib/integrations';
import { displayUrl } from '@/lib/urls';
import { SETTINGS_FIELD_CLASS, SETTINGS_LABEL_CLASS } from '@/lib/ui';
import type { ConnectAttemptStatus } from '@/types/generated';
import type { ConnectDef, ConnectionCard } from '@/types/integrations';
import { usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref } from 'vue';

/**
 * Connecting the account an import source reads through; once connected,
 * ConnectedAccount takes over. Everything this card asks while it waits (the
 * device code, its approval, a key check) goes through plain fetch() against
 * JSON endpoints — never router.*, whose redirect would repaint the page
 * under the user.
 */
const props = defineProps<{ connect: ConnectDef }>();
const connection = defineModel<ConnectionCard | null>('connection', { required: true });

/** A refused call: a message, or validation errors keyed by field. */
interface Refusal {
    message?: string;
    errors?: Record<string, string[]>;
}

type Answer<T> = { ok: true; data: T } | { ok: false; data: Refusal };

// No answer at all (offline, the server down) is our side failing, not the service, and the card says so.
async function call<T>(method: 'GET' | 'POST' | 'DELETE', url: string, body?: unknown): Promise<Answer<T>> {
    const response = await jsonFetch(url, { method, body }).catch((error: unknown) => (isLostAnswer(error) ? null : Promise.reject(error)));
    const data: unknown = (await response?.json().catch(() => ({}))) ?? { message: trans('common.something_went_wrong_please_try_again') };

    return response?.ok ? { ok: true, data: data as T } : { ok: false, data: data as Refusal };
}

const needsConnecting = computed(() => connection.value === null || connection.value.status === 'expired');
// A trip to the service's site that came back refused says why on the page it lands on.
const failure = ref<string | null>(props.connect.method === 'redirect' ? (usePage().props.errors?.[props.connect.errorKey] ?? null) : null);
const busy = ref(false);

// Device flow: the code to type and until when it holds. The page only asks
// "approved yet?" on the service's interval; the server keeps the real pace.
const device = ref<{ userCode: string; url: string; expiresAt: number; interval: number } | null>(null);
const remaining = ref(0);
let pollTimer: number | undefined;
let clockTimer: number | undefined;
// Both the initial request and later polls can outlive the panel or a restart.
let attempt = 0;

function stopDevice(): void {
    attempt++;
    window.clearTimeout(pollTimer);
    window.clearInterval(clockTimer);
    device.value = null;
}

/** What the server said a refusal was, under the card's own field first. */
function refusal(data: Refusal, fallback: string): string {
    return data.errors?.connection?.[0] ?? data.message ?? fallback;
}

async function beginDevice(): Promise<void> {
    stopDevice();
    const asked = attempt;
    failure.value = null;
    fieldErrors.value = {};
    busy.value = true;

    try {
        const { ok, data } = await call<{
            userCode: string;
            verificationUri: string;
            verificationUriComplete: string | null;
            expiresIn: number;
            interval: number;
        }>('POST', route('settings.connections.device.begin', { service: props.connect.service }), { values: values.value });

        if (asked !== attempt) {
            return;
        }

        if (!ok) {
            readErrors(data, trans('import.the_service_could_not_start_the'));

            return;
        }

        device.value = {
            userCode: data.userCode,
            url: data.verificationUriComplete ?? data.verificationUri,
            expiresAt: Date.now() + data.expiresIn * 1000,
            interval: data.interval,
        };
        clockTimer = window.setInterval(() => currentCode(asked), 1000);
        schedulePoll(asked);
    } finally {
        if (asked === attempt) {
            busy.value = false;
        }
    }
}

function expireDevice(): void {
    stopDevice();
    busy.value = false;
    failure.value = trans('import.the_code_expired_start_again');
}

// A sleeping tab can resume with both a poll and a clock tick overdue.
function currentCode(asked: number) {
    if (asked !== attempt || !device.value) {
        return null;
    }

    const left = device.value.expiresAt - Date.now();
    if (left <= 0) {
        expireDevice();

        return null;
    }

    remaining.value = Math.ceil(left / 1000);

    return device.value;
}

function schedulePoll(asked: number): void {
    const code = currentCode(asked);
    if (code) {
        pollTimer = window.setTimeout(() => void poll(asked), code.interval * 1000);
    }
}

type PollAnswer =
    | { status: Exclude<ConnectAttemptStatus, 'connected' | 'failed'> }
    | { status: Extract<ConnectAttemptStatus, 'connected'>; connection: ConnectionCard }
    | { status: Extract<ConnectAttemptStatus, 'failed'>; message: string };

async function poll(asked: number): Promise<void> {
    if (!currentCode(asked)) {
        return;
    }

    const answer = await call<PollAnswer>('POST', route('settings.connections.device.poll', { service: props.connect.service }));
    // A refused or lost poll is just another "not yet".
    const data: PollAnswer = answer.ok ? answer.data : { status: 'pending' };

    if (!currentCode(asked)) {
        return;
    }

    if (data.status === 'connected') {
        stopDevice();
        connection.value = data.connection;
    } else if (data.status === 'expired') {
        expireDevice();
    } else if (data.status === 'failed') {
        stopDevice();
        failure.value = data.message;
    } else {
        schedulePoll(asked);
    }
}

async function cancelDevice(): Promise<void> {
    stopDevice();
    await call('DELETE', route('settings.connections.device.cancel', { service: props.connect.service })).catch(() => undefined);
}

onBeforeUnmount(stopDevice);

// A trip to the service's site: what the way back needs stays on the server,
// the page only follows the address it is given and lands here again.
async function beginRedirect(): Promise<void> {
    failure.value = null;
    busy.value = true;

    const answer = await call<{ url: string }>('POST', route('settings.connections.redirect.begin', { service: props.connect.service }));

    if (!answer.ok) {
        failure.value = refusal(answer.data, trans('import.the_service_could_not_start_the'));
        busy.value = false;

        return;
    }

    window.location.assign(answer.data.url);
}

const countdown = computed(() => {
    const minutes = Math.floor(remaining.value / 60);
    const seconds = String(remaining.value % 60).padStart(2, '0');

    return `${minutes}:${seconds}`;
});

const deviceNotice = computed(() => (device.value ? deviceCodeNotice(remaining.value) : null));

// What the card asks for: an address and key checked once, then the account
// to be picked; or what a device code is asked with.
const values = ref<Record<string, string>>({});
const fieldErrors = ref<Record<string, string>>({});
const choices = ref<{ id: string; label: string }[] | null>(null);
const choice = ref('');

/** A refusal under the fields it names, or on the card: in the server's words, else `fallback`. */
function readErrors(data: Refusal, fallback: string): void {
    fieldErrors.value = Object.fromEntries(
        Object.entries(data.errors ?? {})
            .filter(([key]) => key.startsWith('values.'))
            .flatMap(([key, [message]]) => (message === undefined ? [] : [[key.slice(7), message]])),
    );
    failure.value = Object.keys(fieldErrors.value).length > 0 ? (data.errors?.connection?.[0] ?? null) : refusal(data, fallback);
}

async function verify(): Promise<void> {
    let nothingToPick = false;
    failure.value = null;
    fieldErrors.value = {};
    choices.value = null;
    busy.value = true;

    try {
        const { ok, data } = await call<{ choices: { id: string; label: string }[] }>(
            'POST',
            route('settings.connections.verify', { service: props.connect.service }),
            { values: values.value },
        );

        if (!ok) {
            readErrors(data, trans('common.something_went_wrong_please_try_again'));

            return;
        }

        // Nothing to pick: the key alone is the account, so checking it is connecting.
        nothingToPick = data.choices.length === 0;
        choices.value = nothingToPick ? null : data.choices;
        choice.value = data.choices.length === 1 ? (data.choices[0]?.id ?? '') : '';
    } finally {
        busy.value = false;
    }
    if (nothingToPick) {
        await connectByForm();
    }
}

async function connectByForm(): Promise<void> {
    failure.value = null;
    busy.value = true;

    try {
        const { ok, data } = await call<{ connection: ConnectionCard }>(
            'POST',
            route('settings.connections.connect', { service: props.connect.service }),
            {
                values: values.value,
                choice: choice.value || null,
            },
        );

        if (!ok) {
            readErrors(data, trans('common.something_went_wrong_please_try_again'));

            return;
        }

        connection.value = data.connection;
        values.value = {};
        choices.value = null;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="space-y-4">
        <ConnectedAccount v-if="connection && !needsConnecting" :connect="connect" :connection="connection" />

        <template v-else>
            <p v-if="connection?.status === 'expired'" class="text-danger text-sm">
                {{ trans('import.this_connection_stopped_working_connect_again') }}
            </p>

            <template v-if="connect.method === 'device'">
                <div v-if="device" class="space-y-3">
                    <p class="text-ink text-sm">{{ trans('import.open_the_link_and_approve_this', { service: connect.name }) }}</p>
                    <p class="text-ink font-mono text-2xl font-semibold tracking-widest">{{ device.userCode }}</p>
                    <a
                        :href="device.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="text-brand-soft text-sm font-medium break-all hover:underline"
                    >
                        {{ displayUrl(device.url) }}
                    </a>
                    <p class="text-ink-muted text-sm" aria-hidden="true">
                        {{ trans('import.waiting_for_approval_the_code_is', { time: countdown }) }}
                    </p>
                    <button type="button" class="text-brand-soft text-sm font-medium hover:underline" @click="cancelDevice">
                        {{ trans('common.cancel') }}
                    </button>
                </div>
                <form v-else class="space-y-4" @submit.prevent="beginDevice">
                    <CredentialFields
                        v-if="connect.fields.length"
                        v-model="values"
                        :fields="connect.fields"
                        :id-prefix="`connect-${connect.service}`"
                        :error-of="(key) => fieldErrors[key]"
                    />
                    <Button type="submit" size="sm" :busy="busy">
                        {{ trans('import.connect_service', { service: connect.name }) }}
                    </Button>
                </form>
            </template>

            <Button v-else-if="connect.method === 'redirect'" type="button" size="sm" :busy="busy" @click="beginRedirect">
                {{ trans('import.connect_service', { service: connect.name }) }}
            </Button>

            <form v-else class="space-y-4" @submit.prevent="choices ? connectByForm() : verify()">
                <CredentialFields
                    v-model="values"
                    :fields="connect.fields"
                    :id-prefix="`connect-${connect.service}`"
                    :error-of="(key) => fieldErrors[key]"
                    @edit="choices = null"
                />

                <div v-if="choices" class="grid gap-2">
                    <Label :for="`connect-${connect.service}-choice`" :class="SETTINGS_LABEL_CLASS">{{ trans('import.which_user_are_you') }}</Label>
                    <select :id="`connect-${connect.service}-choice`" v-model="choice" :class="[SETTINGS_FIELD_CLASS, 'w-full']">
                        <option value="" disabled>{{ trans('import.pick_one') }}</option>
                        <option v-for="option in choices" :key="option.id" :value="option.id">{{ option.label }}</option>
                    </select>
                </div>

                <Button type="submit" size="sm" :busy="busy" :disabled="choices !== null && choice === ''">
                    {{ choices ? trans('common.connect') : trans('import.check') }}
                </Button>
            </form>

            <LiveMessage class="text-danger text-sm" :message="failure" urgent />
            <LiveMessage class="sr-only" :message="deviceNotice" />
        </template>
    </div>
</template>
