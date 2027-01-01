<?php

namespace App\Integrations\Import;

use App\Actions\Library\BackfillPlay;
use App\Integrations\Import\Data\ImportPlay;
use App\Integrations\Import\Data\ImportPlayback;
use App\Library\BackfillOutcome;
use App\Library\CatalogRuntime;
use App\Library\Data\IssueReadMapping;
use App\Library\Data\RecordedPlayback;
use App\Library\Data\ReportedPlayback;
use App\Library\Playback;
use App\Library\PlaybackCompletion;
use App\Library\PlaybackReports;
use App\Library\PlayDating;
use App\Library\RecordKind;
use App\Library\ScrobbleDedup;
use App\Models\MediaItem;
use Illuminate\Support\Facades\DB;

/**
 * The plays a row brings for one placed title, each written unless the
 * library already heard of it. A playback a source reports only by how far
 * it got ({@see ImportPlay::$playback}) stands as a viewing when it counts
 * as watched, by its own length or the title's runtime; a title whose
 * length nobody knows cannot tell, and says so rather than guessing. An
 * episode stopped in its credits counts once the next one is seen to start
 * ({@see PlaybackReports}), in this run or a later one.
 */
final readonly class ImportPlays
{
    public function __construct(
        private ScrobbleDedup $dedup,
        private BackfillPlay $play,
        private PlaybackReports $reports,
        private CatalogRuntime $runtime,
    ) {}

    /** @param  list<ImportPlay>  $plays */
    public function write(ImportRun $run, MediaItem $item, string $label, array $plays): void
    {
        foreach ($plays as $play) {
            // A viewing without a date is one the rows with a date do not
            // tell of, wherever they stand in the file.
            if ($play->at === null && $play->playback === null && $play->record !== RecordKind::Backup && $play->dating === PlayDating::Viewing) {
                $run->afterHistory(fn () => $this->writePlay($run, $item, $play));

                continue;
            }

            if ($this->held($run, $item, $play)) {
                // A duplicate can still tell us when the previous episode ended.
                if ($play->playback?->began !== null) {
                    $this->report($run, $item, ReportedPlayback::playing($play->playback->began));
                }

                continue;
            }

            if ($play->playback === null) {
                $this->writePlay($run, $item, $play);
            } else {
                $this->weigh($run, $item, $label, $play, $play->playback);
            }
        }
    }

    private function weigh(ImportRun $run, MediaItem $item, string $label, ImportPlay $play, ImportPlayback $playback): void
    {
        $runtime = $this->runtime->seconds($item);
        $length = $playback->length ?? ($runtime === null ? null : $runtime * $playback->unitsPerSecond);

        if ($length === null) {
            if ($playback->stop === PlaybackStop::Final) {
                $run->skip('import.skip_play_runtime_unknown', ['label' => $label]);
            }

            if ($playback->began !== null) {
                $this->report($run, $item, ReportedPlayback::playing($playback->began));
            }

            return;
        }

        $measured = Playback::at($playback->position, $length, $playback->unitsPerSecond);

        if (PlaybackCompletion::finished($measured)) {
            DB::transaction(function () use ($run, $item, $play, $playback): void {
                $this->writePlay($run, $item, $play);
                $this->report($run, $item, ReportedPlayback::finished($playback->began, $playback->stoppedAt));
            });

            return;
        }

        $recorded = $playback->stoppedAt === null
            ? new RecordedPlayback
            : $this->report($run, $item, ReportedPlayback::stoppedShort($playback->began, $playback->stoppedAt, $measured, $play->at ?? $playback->stoppedAt));

        if ($playback->stop === PlaybackStop::Latest || $this->countedItself($recorded, $item)) {
            return;
        }

        $short = function () use ($run, $label, $measured): void {
            $run->skip('import.skip_play_too_short', [
                'label' => $label,
                'share' => (int) floor($measured->share),
                'threshold' => PlaybackCompletion::threshold(),
            ]);
        };
        $open = $recorded->openStop;

        if ($open === null) {
            $short();

            return;
        }

        // The next episode may still come later in the file and make it count.
        $run->afterHistory(function () use ($open, $short): void {
            if (! $this->reports->counted($open)) {
                $short();
            }
        });
    }

    /**
     * The report kept for the rule of the next episode, and the viewings of
     * the episodes stopped in their credits it makes count, at their stops:
     * together, or a stop marked counted could lose its viewing to a failure.
     */
    private function report(ImportRun $run, MediaItem $item, ReportedPlayback $report): RecordedPlayback
    {
        return DB::transaction(function () use ($run, $item, $report): RecordedPlayback {
            $recorded = $this->reports->record($run->user, $item, $report);

            foreach ($recorded->counted as $stop) {
                $play = new ImportPlay($stop->at, record: RecordKind::PlaybackLog);

                if (! $this->held($run, $stop->episode, $play)) {
                    $this->writePlay($run, $stop->episode, $play);
                }
            }

            return $recorded;
        });
    }

    /** Whether the library holds the viewing already, which the report then counts. */
    private function held(ImportRun $run, MediaItem $item, ImportPlay $play): bool
    {
        $held = $this->dedup->held($run->user, $item, $play->at, $play->dating, $play->precision, $play->outcome, $play->record);

        if ($held === null) {
            return false;
        }

        $run->batch->met($held->play);
        $run->record(ImportedKind::Plays, $held->outcome);

        return true;
    }

    private function writePlay(ImportRun $run, MediaItem $item, ImportPlay $play): void
    {
        // A later tie would take the unavailable attempt's place on retry.
        if ($run->readingsInterrupted($item, $play)) {
            $run->missedAgain(false);

            return;
        }

        $issues = null;
        if ($play->undatedIssueRefs !== null) {
            $issues = $play->priorAttempt
                ? new IssueReadMapping([], priorAttempt: true)
                : $run->placeIssues($item, $play->undatedIssueRefs, $play);
            if ($issues === null) {
                return;
            }
        }

        $write = fn (): BackfillOutcome => $this->play->execute(
            $run->user, $item, $play->at, $play->outcome, $play->amount, $play->cycle,
            $play->dating, $play->source, $play->precision,
            batch: $run->batch, record: $play->record, undatedIssues: $issues,
        );

        $outcome = $play->record === RecordKind::Backup && ($item->parent_id !== null || $issues !== null || $play->cycle >= 2)
            ? $run->restoreReading($item, $write)
            : $write();
        if ($outcome === null) {
            return;
        }
        if ($outcome === BackfillOutcome::Deferred) {
            // A later entry may claim the local attempt. Only the unpaired
            // entries can be local edits or gaps in the account's history.
            $run->afterHistory(fn () => $run->record(ImportedKind::Plays, $write()));

            return;
        }

        $run->record(ImportedKind::Plays, $outcome);
    }

    private function countedItself(RecordedPlayback $recorded, MediaItem $item): bool
    {
        foreach ($recorded->counted as $stop) {
            if ($stop->episode->is($item)) {
                return true;
            }
        }

        return false;
    }
}
