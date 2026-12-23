/**
 * A stand-in for `@/lib/http` that records what the code sent and answers as
 * the test says: `vi.mock('@/lib/http', () => import('@/test/http'))`. The
 * record and the answer start over before every test (test/setup.ts).
 */
import type { JsonFetchOptions } from '@/lib/http';
import { router } from '@inertiajs/vue3';
import { vi } from 'vitest';

/** One request the code under test sent. */
export interface SentRequest {
    url: string;
    method?: string;
    body?: unknown;
}

/** Every request sent, oldest first. */
export const sent: SentRequest[] = [];

// A write that landed and moved nothing else: what the API answers a write that has no states to report.
export const landed = (): Response => new Response(JSON.stringify({ data: {}, states: {} }), { status: 200 });

let answer: (url: string) => Response | Promise<Response> = landed;

/** How the server answers from now on in this test. */
export function answerWith(next: (url: string) => Response | Promise<Response>): void {
    answer = next;
}

/** A rule of the library saying no, in its own words: a validation error, as API v1 sends it. */
export function refusal(message: string): Response {
    return new Response(JSON.stringify({ message, errors: { refused: [message] } }), { status: 422 });
}

export function jsonFetch(url: string, { method, body }: JsonFetchOptions = {}): Promise<Response> {
    sent.push({ url, method, body });

    return Promise.resolve(answer(url));
}

// The readers of an answer stay the real ones: what the user is told is the code under test too.
const actual = await vi.importActual<typeof import('@/lib/http')>('@/lib/http');

export const { failureOf, readData, refusalOf } = actual;

export function resetHttp(): void {
    sent.length = 0;
    answer = landed;
}

/** The store's reload after a write, finished at once: the page's props are the test's to set. */
export function reloadAtOnce(): void {
    vi.spyOn(router, 'reload').mockImplementation(((options: { onFinish?: () => void }) => options.onFinish?.()) as never);
}
