<?php

namespace App\Http\Requests\Concerns;

use App\Library\DateWord;
use App\Library\WatchedAt;
use App\Support\StoredTime;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use LogicException;

/**
 * When something happened, as every write that dates an entry reads it: the
 * 'now' | 'release' | 'unknown' words, or an explicit date on the viewer's
 * clock, not in the future.
 */
trait ReadsMoments
{
    use ReadsViewerCalendar;

    /** An explicit timestamp, with its zone or without: to the minute, the second or a fraction of it, or a bare day. */
    private const TIMESTAMP_FORMATS = [
        '!Y-m-d\TH:i:s.uP',
        '!Y-m-d\TH:i:sP',
        '!Y-m-d\TH:iP',
        '!Y-m-d\TH:i:s.u',
        '!Y-m-d\TH:i:s',
        '!Y-m-d\TH:i',
        '!Y-m-d',
    ];

    /**
     * Validation closure for a field that takes a date or a {@see DateWord}.
     */
    protected function timestampRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (is_string($value) && DateWord::tryFrom($value) !== null) {
                return;
            }

            $date = is_string($value) ? $this->parseDate($value) : null;

            if ($date === null || $date->isFuture()) {
                $fail(__('app.pick_a_valid_date_no_later'));
            }
        };
    }

    /** When a viewing happened, from a value {@see timestampRule()} let through: a {@see DateWord} or a moment. */
    protected function viewingMoment(string $value): WatchedAt
    {
        return match (DateWord::tryFrom($value)) {
            DateWord::Now => WatchedAt::now(),
            DateWord::Release => WatchedAt::releaseDate(),
            DateWord::Unknown => WatchedAt::unknown(),
            null => WatchedAt::at($this->validatedMoment($value)),
        };
    }

    /** A timestamp the rules let through: it parses, or the rules and the parser disagree. */
    protected function validatedMoment(string $value): CarbonImmutable
    {
        return $this->parseDate($value) ?? throw new LogicException("A validated timestamp [{$value}] did not parse.");
    }

    /**
     * A moment with its zone ("Z", which the modal's Date.toISOString sends,
     * or an offset) is that instant. A time or a day without one is the
     * user's own wall clock: what they saw when they watched, wherever the
     * instance keeps its time.
     */
    protected function parseDate(string $value): ?CarbonImmutable
    {
        $calendar = $this->viewerCalendar();

        foreach (self::TIMESTAMP_FORMATS as $format) {
            try {
                $moment = $calendar->read($format, $value);
                // PHP silently advances a local time in a daylight saving gap.
                // A bare day can legitimately begin later than midnight.
                if (str_contains($format, 'H') && ! str_ends_with($format, 'P') && ! str_starts_with($value, $moment->format('Y-m-d\TH:i'))) {
                    return null;
                }

                return StoredTime::of($moment)->startOfMinute();
            } catch (InvalidFormatException) {
                continue;
            }
        }

        return null;
    }
}
