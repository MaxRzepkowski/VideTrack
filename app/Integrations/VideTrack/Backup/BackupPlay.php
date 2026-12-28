<?php

namespace App\Integrations\VideTrack\Backup;

use App\Enums\PlayOutcome;
use App\Library\MutationSource;
use App\Library\PlayDatePrecision;
use App\Support\Payload;
use Carbon\CarbonImmutable;

/**
 * A closed attempt: when, how it ended, what it cost in the type's progress
 * unit (games: minutes, books: pages, manga: chapters), the cycle it belongs
 * to and where it first came in from. Run 1 is the implicit first one and
 * leaves the key out, so a file without cycles reads the same; an entry whose
 * origin was never kept leaves the source out, and so does any older file. An
 * entry dated by its day alone says so; one dated to the moment, as every
 * entry of an older file, leaves the key out.
 */
final readonly class BackupPlay implements BackupEntry
{
    public function __construct(
        public BackupPosition $position,
        public CarbonImmutable $watchedAt,
        public PlayOutcome $outcome,
        public ?int $amount,
        public int $cycle,
        public ?MutationSource $source = null,
        public PlayDatePrecision $precision = PlayDatePrecision::Exact,
    ) {}

    public function toArray(): array
    {
        return [
            ...$this->position->toArray(),
            'watched_at' => $this->watchedAt->toIso8601String(),
            'outcome' => $this->outcome->value,
            'amount' => $this->amount,
            ...($this->cycle >= 2 ? ['cycle' => $this->cycle] : []),
            ...($this->source === null ? [] : ['source' => $this->source->value()]),
            ...($this->precision === PlayDatePrecision::Exact ? [] : ['date_precision' => $this->precision->value]),
        ];
    }

    /**
     * @param  array<mixed>  $entry
     */
    public static function fromArray(array $entry): self
    {
        $position = BackupPosition::fromArray($entry);
        $precision = Payload::enum($entry, 'date_precision', PlayDatePrecision::class) ?? PlayDatePrecision::Exact;
        $date = $entry['watched_at'] ?? null;
        $watchedAt = match ($precision) {
            PlayDatePrecision::Day => Payload::calendarDay($date),
            PlayDatePrecision::Exact => Payload::instant($date),
        };

        return new self(
            $position,
            $watchedAt ?? throw InvalidBackupEntry::because('import.skip_no_watched_at', $entry),
            Payload::enum($entry, 'outcome', PlayOutcome::class)
                ?? throw InvalidBackupEntry::because('import.skip_backup_no_outcome', $entry),
            Payload::positiveInt($entry, 'amount'),
            Payload::positiveInt($entry, 'cycle') ?? 1,
            // One this version cannot read restores as the backup's own.
            MutationSource::tryFromValue(Payload::string($entry, 'source')),
            $precision,
        );
    }
}
