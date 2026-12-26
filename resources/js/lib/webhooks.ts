/*
 * The webhooks page. A webhook's address and secret never come back from the
 * server, so on a saved webhook both fields start empty and an empty one
 * keeps what is saved.
 */
import type { WebhookEventGroup } from '@/types/generated';

export interface WebhookFormValues {
    label: string;
    url: string;
    secret: string;
    events: WebhookEventGroup[];
}

/** A saved webhook can also be off: it stays, and hears nothing. */
export interface SavedWebhookFormValues extends WebhookFormValues {
    enabled: boolean;
}

/** The events ticked, with one group ticked on or off; the order is the form's, not the clicks'. */
export function withGroup(events: WebhookEventGroup[], group: WebhookEventGroup, ticked: boolean, order: WebhookEventGroup[]): WebhookEventGroup[] {
    const chosen = new Set(events);

    if (ticked) {
        chosen.add(group);
    } else {
        chosen.delete(group);
    }

    return order.filter((code) => chosen.has(code));
}

/**
 * What a change to a saved webhook sends: an address or a secret left empty is
 * not sent, so the saved one stays, and neither is a switch left as it was, so
 * a webhook its receiver has closed since stays off.
 */
export function changedWebhook(values: SavedWebhookFormValues, wasEnabled: boolean): Partial<SavedWebhookFormValues> {
    const { url, secret, enabled, ...rest } = values;

    return {
        ...rest,
        ...(url.trim() === '' ? {} : { url }),
        ...(secret.trim() === '' ? {} : { secret }),
        ...(enabled === wasEnabled ? {} : { enabled }),
    };
}
