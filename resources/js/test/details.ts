import type { Chip, DetailRow } from '@/types/media';

/** What the details row `label` says, `undefined` when the page has no such row. */
export const detailValue = (rows: DetailRow[], label: string): string | null | undefined => rows.find((row) => row.label === label)?.value;

/** The words on each chip of a title's header, whatever kind of chip carries them. */
export const chipLabels = (chips: Chip[]): string[] => chips.map((chip) => (typeof chip === 'string' ? chip : chip.label));
