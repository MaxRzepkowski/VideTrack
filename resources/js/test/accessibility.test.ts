import { describe, expect, it } from 'vitest';

// Sources read as text: which pages, frames and dialogs exist, and what their tests check.
const pages = import.meta.glob<string>(['../pages/**/*.vue', '../layouts/**/*.vue'], { query: '?raw', import: 'default', eager: true });
const components = import.meta.glob<string>('../components/**/*.vue', { query: '?raw', import: 'default', eager: true });
const tests = import.meta.glob<string>(['../pages/**/*.test.ts', '../layouts/**/*.test.ts', '../components/**/*.test.ts'], {
    query: '?raw',
    import: 'default',
    eager: true,
});

/** A component that opens a window over the page: its content renders through a portal, away from the page's test. */
const OPENS_A_WINDOW = /<(AppModal|DialogContent|DialogScrollContent|BottomSheet)\b/;

/** The building blocks under `components/ui` are drawn by whoever uses them, and checked there. */
const dialogs = Object.entries(components)
    .filter(([path, source]) => !path.includes('/components/ui/') && OPENS_A_WINDOW.test(source))
    .map(([path]) => path);

const unchecked = (paths: string[]): string[] =>
    paths.filter((path) => !(tests[path.replace(/\.vue$/, '.test.ts')] ?? '').includes('expectAccessible('));

/** Tests that run axe without its time: on a busy runner a large page outlasts Vitest's default. */
const hurried = (): string[] =>
    Object.entries(tests)
        .filter(([, source]) => source.includes('expectAccessible(') && !source.includes('timeout: AXE_TIMEOUT'))
        .map(([path]) => path);

describe('the accessibility check', () => {
    it('reads every page and the frames around them', () => {
        expect(unchecked(Object.keys(pages))).toEqual([]);
    });

    it('reads every window a component opens', () => {
        expect(dialogs.length).toBeGreaterThan(0);
        expect(unchecked(dialogs)).toEqual([]);
    });

    it('gives each axe test the time it needs', () => {
        expect(hurried()).toEqual([]);
    });
});
