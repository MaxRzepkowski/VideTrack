<?php

use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\SetMediaStatus;
use App\Actions\Scrobble\ApplyScrobbleEvent;
use App\Catalog\MediaKind;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Enums\WebhookDeliveryStatus;
use App\Integrations\Scrobble\Data\ScrobbleEvent;
use App\Integrations\Scrobble\DeliveryNote;
use App\Integrations\Scrobble\ScrobbleEventKind;
use App\Library\ScrobbleDedup;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\User;
use Carbon\CarbonImmutable;

test('a late movie finish leaves the newer decision in place', function (bool $onHold) {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();

    if ($onHold) {
        app(SetMediaStatus::class)->execute($user, $movie, MediaUserStatus::OnHold);
    } else {
        app(DropAttempt::class)->execute($user, $movie, WatchedAt::now());
    }

    $event = new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, [], occurredAt: CarbonImmutable::now()->subHour());
    $result = app(ApplyScrobbleEvent::class)->execute($user, $movie, $event);

    expect($result->note)->toBe(DeliveryNote::Superseded)
        ->and($user->mediaStates()->value('status'))->toBe($onHold ? MediaUserStatus::OnHold : null)
        ->and($user->plays()->value('outcome'))->toBe($onHold ? null : PlayOutcome::Dropped);
})->with([true, false]);

test('a late episode cannot take back a newer decision to drop the show', function (bool $followed) {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $first = episodeOf($show, 1, 1);
    $at = CarbonImmutable::now()->subHour();
    $apply = app(ApplyScrobbleEvent::class);
    app(DropAttempt::class)->execute($user, $show, WatchedAt::now());

    if ($followed) {
        $apply->execute($user, $first, new ScrobbleEvent(ScrobbleEventKind::Stop, MediaKind::Episode, [],
            progressPercent: config()->integer('tracker.scrobble.next_episode_floor'), occurredAt: $at));
        $result = $apply->execute($user, episodeOf($show, 1, 2), new ScrobbleEvent(ScrobbleEventKind::Start, MediaKind::Episode, [], occurredAt: $at->addMinute()));
    } else {
        $result = $apply->execute($user, $first, new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Episode, [], occurredAt: $at));
    }

    expect($user->plays()->sole()->outcome)->toBe(PlayOutcome::Dropped)
        ->and($result->status)->toBe(WebhookDeliveryStatus::Ignored)
        ->and($result->note)->toBe(DeliveryNote::Superseded);
})->with([true, false]);

test('a later viewing alone does not prevent an independent earlier viewing from arriving', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    app(MarkWatched::class)->execute($user, $movie, WatchedAt::now());
    $at = CarbonImmutable::now()->subHours(ScrobbleDedup::windowHours() + 1);
    $event = new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, [], occurredAt: $at);

    app(ApplyScrobbleEvent::class)->execute($user, $movie, $event);

    expect($user->plays()->count())->toBe(2);
});
