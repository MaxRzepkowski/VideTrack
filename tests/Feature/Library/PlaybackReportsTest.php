<?php

use App\Library\Data\CountedStop;
use App\Library\Data\ReportedPlayback;
use App\Library\Playback;
use App\Library\PlaybackCompletion;
use App\Library\PlaybackReports;
use App\Library\ScrobbleDedup;
use App\Models\MediaItem;
use App\Models\PlaybackReport;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The rule of the next episode on its own: what each report counts, in
 * either order, and what it leaves alone.
 */
function stopShortAt(CarbonImmutable $at, ?float $share = null): ReportedPlayback
{
    $share ??= (float) config()->integer('tracker.scrobble.next_episode_floor') + 10;

    return ReportedPlayback::stoppedShort(null, $at, Playback::ofShare($share, null), $at);
}

/** @return list<string> the counted stops as "S1E2 at 20:00" */
function countedStops(MediaItem $show, array $counted): array
{
    return array_map(function (CountedStop $stop) use ($show): string {
        $season = $stop->episode->parent()->firstOrFail();

        expect($season->parent_id)->toBe($show->id);

        return "S{$season->number}E{$stop->episode->number} at {$stop->at->format('H:i')}";
    }, $counted);
}

beforeEach(function () {
    $this->show = makeShowTree([1 => ['2020-01-01', '2020-01-08', '2020-01-15'], 2 => ['2021-01-01']]);
    $this->user = User::factory()->create();
    $this->reports = app(PlaybackReports::class);
    $this->stoppedAt = CarbonImmutable::parse('2026-10-10 20:00');
    $this->soon = $this->stoppedAt->addMinutes(PlaybackCompletion::nextEpisodeMinutes() - 1);
});

test('an episode stopped short counts once the next one starts soon after, at its stop', function () {
    $open = $this->reports->record($this->user, episodeOf($this->show, 1, 1), stopShortAt($this->stoppedAt));
    $next = $this->reports->record($this->user, episodeOf($this->show, 1, 2), ReportedPlayback::playing($this->soon));

    expect($open->counted)->toBe([])
        ->and($this->reports->counted((int) $open->openStop))->toBeTrue()
        ->and(countedStops($this->show, $next->counted))->toBe(['S1E1 at 20:00']);
});

test('the next episode reported first makes the stop count when it arrives', function () {
    $this->reports->record($this->user, episodeOf($this->show, 1, 2), ReportedPlayback::playing($this->soon));
    $stop = $this->reports->record($this->user, episodeOf($this->show, 1, 1), stopShortAt($this->stoppedAt));

    expect(countedStops($this->show, $stop->counted))->toBe(['S1E1 at 20:00'])
        ->and($stop->openStop)->toBeNull();
});

test('the last episode of a season is followed by the first of the next', function () {
    $this->reports->record($this->user, episodeOf($this->show, 1, 3), stopShortAt($this->stoppedAt));

    expect(countedStops($this->show, $this->reports->record($this->user, episodeOf($this->show, 2, 1), ReportedPlayback::playing($this->soon))->counted))
        ->toBe(['S1E3 at 20:00']);
});

test('a stop counts once, by the latest of its playback, however many reports of the next one follow', function () {
    $episode = episodeOf($this->show, 1, 1);
    $this->reports->record($this->user, $episode, stopShortAt($this->stoppedAt->subMinutes(3)));
    $this->reports->record($this->user, $episode, stopShortAt($this->stoppedAt));
    $next = episodeOf($this->show, 1, 2);

    expect(countedStops($this->show, $this->reports->record($this->user, $next, ReportedPlayback::playing($this->soon))->counted))->toBe(['S1E1 at 20:00'])
        ->and($this->reports->record($this->user, $next, ReportedPlayback::playing($this->soon->addMinute()))->counted)->toBe([]);
});

test('nothing counts when the next episode starts too late, the stop came too early, or it was someone else\'s', function (Closure $report) {
    $open = $report($this);

    expect($this->reports->counted((int) $open->openStop))->toBeFalse();
})->with([
    'too late' => [function ($test) {
        $open = $test->reports->record($test->user, episodeOf($test->show, 1, 1), stopShortAt($test->stoppedAt));
        $test->reports->record($test->user, episodeOf($test->show, 1, 2), ReportedPlayback::playing($test->stoppedAt->addMinutes(PlaybackCompletion::nextEpisodeMinutes() + 1)));

        return $open;
    }],
    'not the next one' => [function ($test) {
        $open = $test->reports->record($test->user, episodeOf($test->show, 1, 1), stopShortAt($test->stoppedAt));
        $test->reports->record($test->user, episodeOf($test->show, 1, 3), ReportedPlayback::playing($test->soon));

        return $open;
    }],
    'a special' => [function ($test) {
        $special = MediaItem::factory()->episode(MediaItem::factory()->season($test->show, 0)->create(), 1)->create();
        $open = $test->reports->record($test->user, episodeOf($test->show, 1, 3), stopShortAt($test->stoppedAt));
        $test->reports->record($test->user, $special, ReportedPlayback::playing($test->soon));

        return $open;
    }],
    'someone else' => [function ($test) {
        $open = $test->reports->record($test->user, episodeOf($test->show, 1, 1), stopShortAt($test->stoppedAt));
        $test->reports->record(User::factory()->create(), episodeOf($test->show, 1, 2), ReportedPlayback::playing($test->soon));

        return $open;
    }],
]);

test('a stop short of the floor is never kept to count', function () {
    $short = $this->reports->record($this->user, episodeOf($this->show, 1, 1), stopShortAt($this->stoppedAt, config()->integer('tracker.scrobble.next_episode_floor') - 1));

    expect($short->openStop)->toBeNull()
        ->and($this->reports->record($this->user, episodeOf($this->show, 1, 2), ReportedPlayback::playing($this->soon))->counted)->toBe([]);
});

test('an episode finished after a stop on the way closes that stop', function () {
    $episode = episodeOf($this->show, 1, 1);
    $this->reports->record($this->user, $episode, stopShortAt($this->stoppedAt->subMinutes(2)));
    $this->reports->record($this->user, $episode, ReportedPlayback::finished(null, $this->stoppedAt));

    expect($this->reports->record($this->user, episodeOf($this->show, 1, 2), ReportedPlayback::playing($this->soon))->counted)->toBe([]);
});

test('a completion closes only stops within its own viewing', function (?int $duration) {
    $episode = episodeOf($this->show, 1, 1);
    $finished = $this->stoppedAt;
    $began = $duration === null ? null : $finished->subMinutes($duration);
    $earliest = $began ?? $finished->subHours(ScrobbleDedup::windowHours());
    $record = fn (CarbonImmutable $at) => $this->reports->record($this->user, $episode, stopShortAt($at))->openStop;
    $earlier = $record($earliest->subSecond());
    $during = $record($earliest);
    $later = $record($finished->addSecond());

    $this->reports->record($this->user, $episode, ReportedPlayback::finished($began, $finished));

    expect($this->reports->counted($earlier))->toBeFalse()
        ->and($this->reports->counted($during))->toBeTrue()
        ->and($this->reports->counted($later))->toBeFalse();
})->with(['known start' => [35], 'only the finish is known' => [null]]);

test('a film keeps nothing', function () {
    $film = MediaItem::factory()->movie()->create();

    expect($this->reports->record($this->user, $film, stopShortAt($this->stoppedAt))->openStop)->toBeNull()
        ->and(PlaybackReport::query()->count())->toBe(0);
});

test('reports past their keeping are let go as the next ones come in', function () {
    $this->reports->record($this->user, episodeOf($this->show, 1, 1), stopShortAt($this->stoppedAt));

    $this->travel(PlaybackReports::KEEP_HOURS + 1)->hours();
    $this->reports->record($this->user, episodeOf($this->show, 1, 3), ReportedPlayback::playing(CarbonImmutable::now()));

    expect(PlaybackReport::query()->pluck('media_item_id')->all())->toBe([episodeOf($this->show, 1, 3)->id]);
});
