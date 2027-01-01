<?php

namespace App\Http\Requests\Api\V1;

use App\Catalog\MediaRef;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\TitleStore;
use App\Http\Requests\Concerns\ReadsViewerCalendar;
use App\Library\Data\ExpectedCycle;
use App\Library\DateWord;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\WatchCycle;
use App\Support\StoredTime;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use LogicException;

/**
 * A call addressed to one position: `media/{type}/{ref}`. The route holds the
 * ref's shape; this adds its length and turns a type the instance does not
 * serve (unknown, or a module whose keys are not configured) into a resource
 * that does not exist — 404, not an error on a field the client never sent.
 *
 * Used as is where the target is all there is (reading, clearing a
 * rating); the writes that take fields extend it. Timestamp fields share the
 * 'now' | 'release' | 'unknown' | explicit-date convention of logging a play.
 */
class MediaRequest extends FormRequest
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

    protected function prepareForValidation(): void
    {
        abort_unless(app(MediaTypeRegistry::class)->has($this->mediaType()), 404);

        // The address is no field of the request, so it is checked apart from the fields.
        Validator::make(['ref' => $this->mediaRef()], ['ref' => ['max:'.MediaRef::MAX_LENGTH]])->validate();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    public function mediaType(): string
    {
        return (string) $this->route('type');
    }

    public function mediaRef(): string
    {
        return (string) $this->route('ref');
    }

    /**
     * The stored row of the addressed position. A position nobody touched has
     * none yet — reads answer "nothing", writes that need one refuse.
     */
    public function storedItem(): ?MediaItem
    {
        return app(TitleStore::class)->stored($this->mediaType(), $this->mediaRef());
    }

    public function hasIssues(): bool
    {
        return app(MediaTypeRegistry::class)->hasIssues($this->mediaType());
    }

    public function isIssue(): bool
    {
        return app(MediaTypeRegistry::class)->isIssue($this->mediaType());
    }

    /** The cycle the client saw before confirming a destructive change. */
    public function expectedCycle(): ?ExpectedCycle
    {
        return $this->filled('cycle')
            ? new ExpectedCycle($this->integer('cycle'), $this->filled('cycle_id') ? $this->integer('cycle_id') : null)
            : null;
    }

    /** @return list<mixed> */
    protected function cycleIdRule(): array
    {
        return ['sometimes', 'integer', 'min:1', Rule::prohibitedIf($this->integer('cycle') < WatchCycle::FIRST_REWATCH)];
    }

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
