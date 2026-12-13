import { isLostAnswer, reportFailure } from '@/lib/failures';
import { describe, expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';

describe('isLostAnswer', () => {
    it('takes a request with no answer, or none in JSON, for the user to hear of, and nothing else', () => {
        expect(isLostAnswer(new TypeError('Failed to fetch'))).toBe(true);
        expect(isLostAnswer(new SyntaxError('Unexpected token <'))).toBe(true);
        expect(isLostAnswer(new RangeError('Invalid time value'))).toBe(false);
        expect(isLostAnswer('Failed to fetch')).toBe(false);
    });
});

describe('reportFailure', () => {
    it("tells the user in the server's words, else that something went wrong", () => {
        const error = vi.spyOn(toast, 'error').mockImplementation(() => 1);

        reportFailure('This list is not yours.');
        reportFailure();

        expect(error.mock.calls.map(([message]) => message)).toEqual(['This list is not yours.', 'Something went wrong. Please try again.']);
    });
});
