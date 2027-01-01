<?php

namespace App\Integrations\Import\Data;

use App\Enums\PlayOutcome;
use App\Integrations\Import\ImportPlays;
use App\Library\MutationSource;
use App\Library\PlayDatePrecision;
use App\Library\PlayDating;
use App\Library\RecordKind;
use App\Support\Payload;
use Carbon\CarbonImmutable;

/**
 * One closed attempt, kept without a date when the source gives none.
 * $amount is the cost
 * in the type's progress unit. $cycle is the cycle as the source numbers it
 * (1 the first, 2 and up a rewatch); null places the play in the cycle under
 * way on its date, the first without one.
 *
 * $record says what the entry comes from, and so what a completed viewing
 * is weighed against: one another source already logged a few hours off
 * stands for it ({@see RecordKind}).
 *
 * $dating says what $at is: the viewing's moment, only the source's last
 * activity on the title, which moves from one export to the next, or only
 * when the source was told, which leaves the play without a date. A source
 * that dates by day alone says so by {@see self::onDay()}: the same viewing
 * logged elsewhere with its hour is that day's, not one around its noon.
 *
 * $playback is for a source that knows how far a playback got but not
 * whether it was a viewing (a media server's log, a player's saved
 * position): the play stands only when the playback counts as watched,
 * weighed once the title is placed ({@see ImportPlays}).
 */
final readonly class ImportPlay
{
    /** @param list<string>|null $undatedIssueRefs issue identities already mapped to a legacy counter in the backup */
    public function __construct(
        public ?CarbonImmutable $at = null,
        public PlayOutcome $outcome = PlayOutcome::Completed,
        public ?int $amount = null,
        public ?int $cycle = null,
        public PlayDating $dating = PlayDating::Viewing,
        public ?ImportPlayback $playback = null,
        /** Where the entry first came in, for a history that kept it (a backup); null for the import itself. */
        public ?MutationSource $source = null,
        public RecordKind $record = RecordKind::History,
        public PlayDatePrecision $precision = PlayDatePrecision::Exact,
        public ?array $undatedIssueRefs = null,
        public bool $priorAttempt = false,
    ) {}

    /** A viewing the source dates by its day alone ({@see Payload::day()}), with no hour. */
    public static function onDay(?CarbonImmutable $at, ?int $amount = null): self
    {
        return new self($at, amount: $amount, precision: PlayDatePrecision::Day);
    }

    /** A viewing on its day where the source gives one, else only listed there by $listedAt ({@see PlayDating::Listed}). */
    public static function onDayOrListed(?CarbonImmutable $day, ?CarbonImmutable $listedAt, ?int $amount = null): self
    {
        return $day === null ? new self($listedAt, amount: $amount, dating: PlayDating::Listed) : self::onDay($day, $amount);
    }
}
