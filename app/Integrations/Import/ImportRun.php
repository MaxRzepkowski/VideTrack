<?php

namespace App\Integrations\Import;

use App\Catalog\ProviderBusy;
use App\Catalog\WaitOutBusy;
use App\Integrations\Import\Data\ImportInput;
use App\Integrations\Import\Data\ImportOutcome;
use App\Integrations\Import\Data\ImportPlay;
use App\Integrations\Import\Data\MediaSubject;
use App\Integrations\Import\Rows\EpisodeRunRow;
use App\Library\BackfillBatch;
use App\Library\BackfillOutcome;
use App\Library\Data\IssueReadMapping;
use App\Library\RecordKind;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\User;
use App\Support\ExternalServiceException;
use App\Support\NotFoundAtService;
use App\Support\Sentences;
use App\Support\ServiceUnavailable;
use Closure;
use Illuminate\Support\Number;
use LogicException;

/**
 * One pass through an import. A retry rebuilds its lookups, pending steps
 * and report from the input. The batch remembers which plays belong to the task.
 */
final class ImportRun
{
    /** The longest wait a busy catalog provider asks for that the run sleeps through in place. */
    public const LONGEST_WAIT_IN_PLACE_SECONDS = 10;

    /** How many such waits one question takes before the run is postponed instead. */
    public const MOST_WAITS_IN_PLACE = 5;

    /** @var array<string, MediaList> list key => list */
    private array $lists = [];

    /** @var array<string, true> titles placed by name rather than by id — the user is told how many */
    private array $matchedByTitle = [];

    /** @var array<string, int> kind => entries written */
    private array $imported = [];

    /** @var array<string, int> kind => entries the library held already, or its rules kept out */
    private array $held = [];

    /** @var array<string, int> kind => entries where the user's own value stays */
    private array $kept = [];

    /** @var array<string, int> kind => entries another record holds a little apart, told apart from the same entry met again */
    private array $duplicates = [];

    /** Entries whose title nobody could find: no match for their ids or name, or a reference the provider does not know. */
    private int $unrecognized = 0;

    /** Entries left out for another reason: a row without what it takes, a rule, a service that did not answer. */
    private int $skipped = 0;

    private bool $temporarilyUnavailable = false;

    /** Settings a backup restored onto the account. */
    private int $settingsRestored = 0;

    /** Events a backup took off the account's calendar again. */
    private int $hiddenEventsRestored = 0;

    /** @var list<string> */
    private array $errors = [];

    /** @var list<Closure(): void> */
    private array $afterHistory = [];

    /** @var array<string, true> a missing issue mapping left a gap in the order of tied attempts */
    private array $interruptedReadings = [];

    public function __construct(
        public readonly User $user,
        public readonly string $locale,
        public readonly BackfillBatch $batch,
        private readonly ImportCatalog $catalog,
        private readonly ImportIssueHistory $readings,
    ) {}

    /** @param Closure(): BackfillOutcome $write */
    public function restoreReading(MediaItem $item, Closure $write): ?BackfillOutcome
    {
        return $this->readings->write($this, $item, $write);
    }

    public function ensureReadingOrder(MediaItem $series, int $minimum): void
    {
        $this->catalog->ensureReadingOrder($this, $series, $minimum);
    }

    public function place(MediaSubject $subject): ?MediaItem
    {
        return $this->catalog->subject($this, $subject);
    }

    public function issueSeries(MediaSubject $subject): ?MediaItem
    {
        return $this->catalog->issueSeries($this, $subject);
    }

    public function placeEpisode(EpisodeRunRow $row, int $number): ?MediaItem
    {
        return $this->catalog->episode($this, $row, $number);
    }

    /** @param list<string> $refs */
    public function placeIssues(MediaItem $series, array $refs, ?ImportPlay $play = null): ?IssueReadMapping
    {
        try {
            return $this->catalog->issueMapping($this, $series, $refs);
        } catch (ExternalServiceException $e) {
            if ($play !== null) {
                $this->interruptedReadings[$this->firstCycleTie($series, $play)] = true;
            }
            $this->notPlaced($series->title, $e);

            return null;
        }
    }

    public function readingsInterrupted(MediaItem $item, ImportPlay $play): bool
    {
        return $this->interruptedReadings !== [] && $play->record === RecordKind::Backup && $play->cycle === 1
            && isset($this->interruptedReadings[$this->firstCycleTie($item, $play)]);
    }

    private function firstCycleTie(MediaItem $series, ImportPlay $play): string
    {
        $at = $play->at ?? throw new LogicException('A backup must date every closed attempt.');

        return BackfillBatch::tieKey($series, null, $play->precision->stamp($at), $play->precision, $play->outcome);
    }

    /** @return list<int> */
    public function placedIds(): array
    {
        return $this->catalog->placedIds();
    }

    /**
     * $ask's answer, a busy catalog provider waited out: a short wait here,
     * and the same question again; a longer one postpones the whole run
     * ({@see ImportPostponed}); one past what a run waits for (a daily
     * budget) is this entry's loss, as any provider that would not answer.
     *
     * @template T
     *
     * @param  Closure(): T  $ask
     * @return T
     *
     * @throws ExternalServiceException the provider could not be asked
     * @throws ImportPostponed
     */
    public function waitingOutBusy(Closure $ask): mixed
    {
        try {
            return WaitOutBusy::ask($ask, fn (ProviderBusy $busy, int $waits): bool => $busy->retryAfterSeconds <= self::LONGEST_WAIT_IN_PLACE_SECONDS
                && $waits < self::MOST_WAITS_IN_PLACE);
        } catch (ProviderBusy $e) {
            throw $e->retryAfterSeconds > ImportPostponed::LONGEST_WAIT_SECONDS ? $e : new ImportPostponed($e);
        }
    }

    /**
     * An entry the service behind it could not place: it would not answer,
     * or it answered that it knows no such title, and then the entry is
     * unrecognized.
     */
    public function notPlaced(string $label, ExternalServiceException $e): void
    {
        if ($e instanceof ServiceUnavailable) {
            $this->temporarilyUnavailable = true;
        }

        // The service's refusal is worded by its client, without the request.
        $replace = ['label' => $label, 'reason' => $e->wording($this->locale)];

        $e instanceof NotFoundAtService
            ? $this->unrecognized('import.skip_unavailable', $replace)
            : $this->skip('import.skip_unavailable', $replace);
    }

    /**
     * The list a row writes to, made by $make the first time the run meets it.
     *
     * @param  Closure(): MediaList  $make
     */
    public function list(string $key, Closure $make): MediaList
    {
        return $this->lists[$key] ??= $make();
    }

    /**
     * What waits for the run's history to be in, so the order of the rows
     * does not decide: a status the file gives a title (on hold, dropped),
     * which is what the title is now, so a viewing a later row brings must
     * not close it nor refuse it; a note that a playback fell short, which a
     * later row may still make count.
     *
     * @param  Closure(): void  $step
     */
    public function afterHistory(Closure $step): void
    {
        $this->afterHistory[] = $step;
    }

    /** Apply pending statuses only while the profile that supplied them is still connected. */
    public function finishHistory(ImportInput $input): void
    {
        if ($this->afterHistory !== []) {
            ImportConnections::ensureCurrent($input, $this->user->id);
        }

        $this->batch->finishExactMatches();
        [$steps, $this->afterHistory] = [$this->afterHistory, []];
        foreach ($steps as $step) {
            $step();
        }
    }

    /** Repeated rows count separately, even though only one error is shown for a missing title. */
    public function missedAgain(bool $unrecognized): void
    {
        $unrecognized ? $this->unrecognized++ : $this->skipped++;
    }

    public function matchedByTitle(string $key): void
    {
        $this->matchedByTitle[$key] = true;
    }

    /**
     * What became of one entry. An entry the rules keep out counts as held
     * already: the library knows better than the file, as it does of what
     * it holds.
     */
    public function record(ImportedKind $kind, BackfillOutcome $outcome): void
    {
        $key = $kind->value;
        match ($outcome) {
            BackfillOutcome::Deferred => throw new LogicException('A deferred play has no final count yet.'),
            BackfillOutcome::Written => $this->imported[$key] = ($this->imported[$key] ?? 0) + 1,
            BackfillOutcome::Differs => $this->kept[$key] = ($this->kept[$key] ?? 0) + 1,
            BackfillOutcome::Duplicate => $this->duplicates[$key] = ($this->duplicates[$key] ?? 0) + 1,
            BackfillOutcome::Present, BackfillOutcome::Refused => $this->held[$key] = ($this->held[$key] ?? 0) + 1,
        };
    }

    /** An event a backup took off the calendar, which it was still on. */
    public function restoredHiddenEvent(): void
    {
        $this->hiddenEventsRestored++;
    }

    /** A setting from a backup: counted when the account took it; one the account keeps is no news. */
    public function restoredSetting(bool $changed): void
    {
        if ($changed) {
            $this->settingsRestored++;
        }
    }

    /**
     * An entry left out, with why, in the user's language. The same
     * unresolvable show repeats for every episode row; one message per cause
     * keeps the run readable.
     *
     * @param  array<string, string|int>  $replace
     */
    public function skip(string $key, array $replace = []): void
    {
        $this->skipped++;
        $this->note(__($key, $replace, $this->locale));
    }

    /**
     * An entry whose title nobody could find, with what was tried.
     *
     * @param  array<string, string|int>  $replace
     */
    public function unrecognized(string $key, array $replace = []): void
    {
        $this->unrecognized++;
        $this->note(__($key, $replace, $this->locale));
    }

    private function summary(): string
    {
        $counts = ['unrecognized' => $this->written($this->unrecognized), 'skipped' => $this->written($this->skipped)];

        foreach (ImportedKind::cases() as $kind) {
            $counts[$kind->value] = $this->written($this->imported[$kind->value] ?? 0);
        }

        return __('import.run_summary', $counts, $this->locale);
    }

    /** @param  array<array-key, mixed>|null  $position  the next position of an incremental feed */
    public function report(int $total, int $processed, ?array $position = null): ImportOutcome
    {
        $sentences = [$this->counted('import.run_processed', $total > 0 ? $total : $processed), $this->summary()];

        if ($this->matchedByTitle !== []) {
            $sentences[] = $this->counted('import.run_matched_by_name', count($this->matchedByTitle));
        }

        if ($this->held !== []) {
            $sentences[] = __('import.run_held', ['counts' => $this->countList($this->held)], $this->locale);
        }

        if ($this->duplicates !== []) {
            $sentences[] = __('import.run_duplicates', ['counts' => $this->countList($this->duplicates)], $this->locale);
        }

        if ($this->kept !== []) {
            $sentences[] = __('import.run_kept', ['counts' => $this->countList($this->kept)], $this->locale);
        }

        // Only a backup brings settings: a sentence of its own rather than a nought in every other report.
        if ($this->settingsRestored > 0) {
            $sentences[] = $this->counted('import.run_settings_restored', $this->settingsRestored);
        }

        if ($this->hiddenEventsRestored > 0) {
            $sentences[] = $this->counted('import.run_hidden_events_restored', $this->hiddenEventsRestored);
        }

        $undated = $this->batch->undatedReadsRestored();
        if ($undated > 0) {
            $sentences[] = $this->counted('import.run_undated_issue_reads_restored', $undated);
        }

        if ($position !== null && $this->temporarilyUnavailable) {
            $sentences[] = __('import.run_retry_range', [], $this->locale);

            return ImportOutcome::retryRange(Sentences::joined($sentences, $this->locale), $this->errors);
        }

        return ImportOutcome::finished(Sentences::joined($sentences, $this->locale), $this->errors, $position);
    }

    public function progress(int $processed, int $total, ImportInput $input): string
    {
        // Check at progress intervals instead of querying the connection for every entry.
        ImportConnections::ensureCurrent($input, $this->user->id);

        return $total > 0
            ? __('import.run_processing_of', ['processed' => $this->written($processed), 'total' => $this->written($total), 'summary' => $this->summary()], $this->locale)
            : __('import.run_processing', ['processed' => $this->written($processed), 'summary' => $this->summary()], $this->locale);
    }

    /** A sentence about how many, the number written as the user's language groups it. */
    private function counted(string $key, int $count): string
    {
        return trans_choice($key, $count, ['count' => $this->written($count)], $this->locale);
    }

    private function written(int $count): string
    {
        return (string) Number::format($count, locale: $this->locale);
    }

    /** @param  array<string, int>  $counts */
    private function countList(array $counts): string
    {
        $parts = [];

        foreach (ImportedKind::cases() as $kind) {
            if (isset($counts[$kind->value])) {
                $parts[] = __('import.kind_count', ['kind' => $kind->noun($this->locale), 'count' => $this->written($counts[$kind->value])], $this->locale);
            }
        }

        return implode(__('common.count_separator', [], $this->locale), $parts);
    }

    private function note(string $error): void
    {
        if (! in_array($error, $this->errors, true)) {
            $this->errors[] = $error;
        }
    }
}
