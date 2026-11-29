/** Whether the reader asked their system for less motion. */
export function prefersReducedMotion(): boolean {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/**
 * How a scroll the app starts itself moves: it glides, unless the reader asked
 * for less motion, who lands there at once. The stylesheet's rule covers
 * scrolling done by the browser; a script's `behavior: 'smooth'` bypasses it.
 */
export function scrollMotion(): ScrollBehavior {
    return prefersReducedMotion() ? 'auto' : 'smooth';
}
