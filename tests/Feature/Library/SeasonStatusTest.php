<?php

use App\Actions\Library\BackfillStatus;
use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\ResumeAttempt;
use App\Actions\Library\SetMediaStatus;
use App\Actions\Library\StartRewatch;
use App\Enums\MediaUserStatus;
use App\Enums\PositionStatus;
use App\Library\BackfillBatch;
use App\Library\LibraryStates;
use App\Library\LoggedSessions;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\UndoneDrop;
use App\Models\User;
use Carbon\CarbonImmutable;

function showWithHoldAfterDrop(User $user): MediaItem
{
    $show = makeShowTree([
        0 => ['2019-01-01'],
        1 => ['2020-01-01'],
        2 => ['2021-01-01', '2021-01-08'],
        3 => ['2022-01-01'],
    ]);

    app(MarkWatched::class)->execute($user, seasonOf($show, 1), WatchedAt::at(CarbonImmutable::parse('2025-12-01')));
    app(MarkWatched::class)->execute($user, episodeOf($show, 2, 1), WatchedAt::at(CarbonImmutable::parse('2026-01-01')));
    app(DropAttempt::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-02-01')));
    app(BackfillStatus::class)->execute($user, $show, MediaUserStatus::OnHold, BackfillBatch::begin($user), CarbonImmutable::parse('2026-03-01'));

    return $show;
}

test('only the started season inherits a show hold imported after a drop', function (bool $rebuild) {
    $user = User::factory()->create();
    $show = showWithHoldAfterDrop($user);

    if ($rebuild) {
        projectLibrary($user);
    }

    $states = app(LibraryStates::class);
    expect($states->resolveItem($user, $show))
        ->status->toBe(PositionStatus::OnHold)
        ->droppedAt->toBeNull()
        ->statusInherited->toBeFalse();
    expect($states->resolveItem($user, seasonOf($show, 2)))
        ->rootStatus->toBe(PositionStatus::OnHold)
        ->status->toBe(PositionStatus::OnHold)
        ->statusInherited->toBeTrue()
        ->droppedAt->toBeNull()
        ->inProgress->toBeFalse();

    foreach ([0, 1, 3] as $number) {
        expect($states->resolveItem($user, seasonOf($show, $number)))
            ->rootStatus->toBe(PositionStatus::OnHold)
            ->status->toBeNull()
            ->statusInherited->toBeFalse()
            ->droppedAt->toBeNull()
            ->watched->toBe($number === 1);
    }
})->with(['after import' => false, 'after a full rebuild' => true]);

test('clearing a hold preserves the earlier drop in the same cycle', function (bool $fromSeason, LoggedSessions $sessions) {
    $user = User::factory()->create();
    $show = showWithHoldAfterDrop($user);
    $season = seasonOf($show, 2);
    $history = $user->plays()->orderBy('id')->get()->toArray();

    app(ResumeAttempt::class)->execute($user, $fromSeason ? $season : $show, $sessions);

    expect($user->plays()->orderBy('id')->get()->toArray())->toBe($history)
        ->and(UndoneDrop::query()->exists())->toBeFalse();

    $states = app(LibraryStates::class);
    $droppedAt = CarbonImmutable::parse('2026-02-01')->toIso8601String();
    expect($states->resolveItem($user, $show))
        ->status->toBe(PositionStatus::Dropped)
        ->droppedAt->toBe($droppedAt);
    expect($states->resolveItem($user, $season))
        ->rootStatus->toBe(PositionStatus::Dropped)
        ->status->toBe(PositionStatus::Dropped)
        ->statusInherited->toBeTrue()
        ->droppedAt->toBe($droppedAt);
})->with(['show' => false, 'season' => true])->with(LoggedSessions::cases());

test('resuming a paused rewatch never exposes a drop from the previous cycle', function () {
    $user = User::factory()->create();
    $show = showWithHoldAfterDrop($user);
    $season = seasonOf($show, 2);
    app(StartRewatch::class)->execute($user, $show);
    app(MarkWatched::class)->execute($user, episodeOf($show, 2, 1), WatchedAt::now());
    app(SetMediaStatus::class)->execute($user, $show, MediaUserStatus::OnHold);
    $history = $user->plays()->orderBy('id')->get()->toArray();

    $states = app(LibraryStates::class);
    expect($states->resolveItem($user, $season))
        ->status->toBe(PositionStatus::OnHold)
        ->statusInherited->toBeTrue()
        ->droppedAt->toBeNull();

    app(ResumeAttempt::class)->execute($user, $season);

    expect($user->plays()->orderBy('id')->get()->toArray())->toBe($history);
    expect($states->resolveItem($user, $show)->status)->toBeNull();
    expect($states->resolveItem($user, $season))
        ->rootStatus->toBeNull()
        ->status->toBeNull()
        ->statusInherited->toBeFalse()
        ->droppedAt->toBeNull()
        ->inProgress->toBeTrue();
});

test('a season status clears independently before the show hold is inherited', function (PositionStatus $own) {
    $user = User::factory()->create();
    $show = showWithHoldAfterDrop($user);
    $season = seasonOf($show, 2);
    $skippedAt = CarbonImmutable::parse('2026-04-01');

    if ($own === PositionStatus::Dropped) {
        app(DropAttempt::class)->execute($user, $season, WatchedAt::at($skippedAt));
    } else {
        // Only a root can be put on hold, but a stored season hold is still its own.
        MediaUserState::factory()->for($user)->onHold()->create(['media_item_id' => $season->id]);
        projectLibrary($user);
    }

    $states = app(LibraryStates::class);
    expect($states->resolveItem($user, $season))
        ->rootStatus->toBe(PositionStatus::OnHold)
        ->status->toBe($own)
        ->statusInherited->toBeFalse()
        ->droppedAt->toBe($own === PositionStatus::Dropped ? $skippedAt->toIso8601String() : null);

    app(ResumeAttempt::class)->execute($user, $season);

    expect($states->resolveItem($user, $show)->status)->toBe(PositionStatus::OnHold);
    expect($states->resolveItem($user, $season))
        ->rootStatus->toBe(PositionStatus::OnHold)
        ->status->toBe(PositionStatus::OnHold)
        ->statusInherited->toBeTrue()
        ->droppedAt->toBeNull();
})->with([PositionStatus::OnHold, PositionStatus::Dropped]);
