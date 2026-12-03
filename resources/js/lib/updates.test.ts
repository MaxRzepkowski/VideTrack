import { levelLook, statusLook } from '@/lib/tasks';
import { adminVersionLine, memberVersionLine, versionLook } from '@/lib/updates';
import type { VersionStatus } from '@/types/generated';
import { describe, expect, it } from 'vitest';

function status(state: VersionStatus['state'], fields: Partial<VersionStatus> = {}): VersionStatus {
    return { version: '0.6.0', state, latest: null, url: null, checkedAt: null, ...fields };
}

const RELEASE = 'https://github.com/example/videtrack/releases/tag/v0.7.0';
const CHECKED = '2026-10-10T10:30:00+00:00';

describe('the line under the version', () => {
    it('gives the admin every state in words, a newer release linked to its page', () => {
        expect(adminVersionLine(status('unchecked'))).toEqual({ text: 'Checking for updates…' });
        const current = adminVersionLine(status('up-to-date', { latest: '0.6.0', checkedAt: CHECKED }));
        expect(current?.text).toBe('You have the newest version');
        expect(current?.detail).toMatch(/^Checked Oct 10, 2026/);
        expect(adminVersionLine(status('behind', { latest: '0.7.0', url: RELEASE }))).toEqual({ text: 'Version 0.7.0 is available', url: RELEASE });
        expect(adminVersionLine(status('unanswered'))).toEqual({ text: 'Could not check for updates' });
        expect(adminVersionLine(status('off'))).toEqual({ text: 'Checking for updates is turned off' });
        expect(adminVersionLine(status('from-source'))).toEqual({ text: 'A development version is not compared with releases' });
    });

    it('tells anyone else who to ask about a newer release, and keeps a failed or switched-off check to the admin', () => {
        expect(memberVersionLine(status('behind', { latest: '0.7.0', url: RELEASE }))).toEqual({
            text: 'Version 0.7.0 is available',
            detail: 'Contact your administrator',
        });
        expect(memberVersionLine(status('unchecked'))?.text).toBe('Checking for updates…');
        expect(memberVersionLine(status('up-to-date', { checkedAt: CHECKED }))?.text).toBe('You have the newest version');

        for (const state of ['unanswered', 'off', 'from-source'] as const) {
            expect(memberVersionLine(status(state))).toBeNull();
        }
    });

    it('refuses a state without the field it reads rather than say an empty version', () => {
        expect(() => adminVersionLine(status('behind', { url: RELEASE }))).toThrow('latest');
        expect(() => memberVersionLine(status('up-to-date'))).toThrow('checkedAt');
    });
});

describe('the look of the line', () => {
    it('borrows what the same meaning looks like on the task pages, and keeps a quiet state quiet', () => {
        expect(versionLook('unchecked')).toEqual(statusLook('started'));
        expect(versionLook('up-to-date')).toEqual(levelLook('ok'));
        expect(versionLook('unanswered')).toEqual(levelLook('warning'));
        expect(versionLook('behind').tone).toBe('text-brand-soft');
        expect(versionLook('off')).toEqual({ tone: 'text-ink-muted' });
        expect(versionLook('from-source')).toEqual({ tone: 'text-ink-muted' });
    });
});
