<?php

namespace App\Integrations\Import;

use App\Actions\Library\BackfillPlay;
use App\Integrations\Import\Data\ImportPlay;
use App\Library\Playback;
use App\Library\PlaybackCompletion;
use App\Library\ScrobbleDedup;
use App\Models\MediaItem;

/**
 * The plays a row brings for one placed title, each written unless the
 * library already heard of it. A playback a source could only time
 * ({@see ImportPlay::$playedSeconds}) stands as a viewing when it covers
 * enough of the title's runtime; a title whose runtime nobody knows cannot
 * tell, and says so rather than guessing.
 */
final readonly class ImportPlays
{
    private const SECONDS_PER_MINUTE = 60;

    public function __construct(private ScrobbleDedup $dedup, private BackfillPlay $play) {}

    /** @param  list<ImportPlay>  $plays */
    public function write(ImportRun $run, MediaItem $item, string $label, array $plays): void
    {
        $user = $run->user;

        foreach ($plays as $play) {
            if ($this->dedup->heardBefore($user, $item, $play->at, $play->dating, $play->outcome, $play->record)) {
                continue;
            }

            if ($play->playedSeconds !== null && ! $this->covers($run, $item, $label, $play->playedSeconds)) {
                continue;
            }

            $run->wrote('plays', $this->play->execute($user, $item, $play->at, $play->outcome, $play->amount, $play->cycle, $play->dating, $play->source));
        }
    }

    /** Whether a timed playback stands as a viewing; why not is said in the run's report. */
    private function covers(ImportRun $run, MediaItem $item, string $label, int $seconds): bool
    {
        if ($item->runtime === null || $item->runtime <= 0) {
            $run->skip('import.skip_play_runtime_unknown', ['label' => $label]);

            return false;
        }

        $playback = Playback::at($seconds, $item->runtime * self::SECONDS_PER_MINUTE);

        if (PlaybackCompletion::finished($playback)) {
            return true;
        }

        $run->skip('import.skip_play_too_short', [
            'label' => $label,
            'share' => (int) floor($playback->share),
            'threshold' => PlaybackCompletion::threshold(),
        ]);

        return false;
    }
}
