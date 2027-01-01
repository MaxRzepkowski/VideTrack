<?php

namespace App\Integrations\VideTrack\Backup;

use App\Enums\PlayOutcome;
use App\Integrations\Trakt\TraktZipSource;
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
 * entry of an older file, leaves the key out. An entry nobody knows the date
 * of says so with a null date; one without the key is broken.
 */
final readonly class BackupPlay implements BackupEntry
{
    /**
     * @param  list<string>|null  $undatedIssueRefs  null before mapping, [] when no mapped issues remain
     * @param  list<string>  $pendingIssueRefs  unavailable in the index when this attempt was restored
     */
    public function __construct(
        public BackupPosition $position,
        public ?CarbonImmutable $watchedAt,
        public PlayOutcome $outcome,
        public ?int $amount,
        public int $cycle,
        public ?MutationSource $source = null,
        public PlayDatePrecision $precision = PlayDatePrecision::Exact,
        public ?array $undatedIssueRefs = null,
        public array $pendingIssueRefs = [],
        public bool $priorAttempt = false,
    ) {}

    /** @return list<string>|null */
    public function issueRefs(): ?array
    {
        return $this->undatedIssueRefs === null ? null : [...$this->undatedIssueRefs, ...$this->pendingIssueRefs];
    }

    public function toArray(): array
    {
        return [
            ...$this->position->toArray(),
            'watched_at' => $this->watchedAt?->toIso8601String(),
            'outcome' => $this->outcome->value,
            'amount' => $this->amount,
            ...($this->cycle >= 2 ? ['cycle' => $this->cycle] : []),
            ...($this->source === null ? [] : ['source' => $this->source->value()]),
            ...($this->precision === PlayDatePrecision::Exact ? [] : ['date_precision' => $this->precision->value]),
            ...($this->undatedIssueRefs === null ? [] : ['undated_issue_refs' => $this->undatedIssueRefs]),
            ...($this->pendingIssueRefs === [] ? [] : ['pending_issue_refs' => $this->pendingIssueRefs]),
            ...($this->priorAttempt ? ['prior_attempt' => true] : []),
        ];
    }

    /**
     * @param  array<mixed>  $entry
     */
    public static function fromArray(array $entry): self
    {
        $position = BackupPosition::fromArray($entry);
        $refs = null;
        if (array_key_exists('undated_issue_refs', $entry)) {
            $refs = Payload::texts($entry['undated_issue_refs']);
            if ($position->type !== 'comic' || $entry['undated_issue_refs'] !== $refs
                || (array_key_exists('cycle', $entry) && Payload::positiveInt($entry, 'cycle') !== 1)) {
                throw InvalidBackupEntry::because('import.skip_backup_issue_refs', $entry);
            }
        }
        $pending = [];
        if (array_key_exists('pending_issue_refs', $entry)) {
            $pending = Payload::texts($entry['pending_issue_refs']);
            if ($refs === null || $entry['pending_issue_refs'] !== $pending) {
                throw InvalidBackupEntry::because('import.skip_backup_issue_refs', $entry);
            }
        }
        $outcome = Payload::enum($entry, 'outcome', PlayOutcome::class);
        $prior = array_key_exists('prior_attempt', $entry);
        if ($prior && ($entry['prior_attempt'] !== true || $outcome !== PlayOutcome::Dropped || $refs !== [] || $pending !== [])) {
            throw InvalidBackupEntry::because('import.skip_backup_issue_refs', $entry);
        }
        $date = $entry['watched_at'] ?? null;
        $precision = $date === null ? PlayDatePrecision::Exact : Payload::enum($entry, 'date_precision', PlayDatePrecision::class) ?? PlayDatePrecision::Exact;
        $watchedAt = match ($precision) {
            PlayDatePrecision::Day => Payload::calendarDay($date),
            PlayDatePrecision::Exact => Payload::instant($date),
        };

        if ($watchedAt === null && ($date !== null || ! array_key_exists('watched_at', $entry))) {
            throw InvalidBackupEntry::because('import.skip_no_watched_at', $entry);
        }

        $source = MutationSource::tryFromValue(Payload::string($entry, 'source'));

        // A backup from a version that kept Trakt's word for an unknown date.
        if ($watchedAt !== null && $source?->value() === MutationSource::import(TraktZipSource::CODE)->value()) {
            $watchedAt = TraktZipSource::known($watchedAt);
        }

        return new self(
            $position,
            $watchedAt,
            $outcome ?? throw InvalidBackupEntry::because('import.skip_backup_no_outcome', $entry),
            Payload::positiveInt($entry, 'amount'),
            Payload::positiveInt($entry, 'cycle') ?? 1,
            // One this version cannot read restores as the backup's own.
            $source,
            $precision,
            $refs,
            $pending,
            $prior,
        );
    }
}
