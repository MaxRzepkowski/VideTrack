<?php

use App\Actions\Library\DropAttempt;
use App\Actions\Library\LogProgress;
use App\Actions\Library\UpdatePlay;
use App\Enums\PlayOutcome;
use App\Integrations\Generic\GenericScrobbleSource;
use App\Integrations\Scrobble\DeliveryNote;
use App\Library\Data\PlayCorrection;
use App\Library\ScrobbleDedup;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Carbon\CarbonInterface;

beforeEach(function () {
    enableBooksModule();
    $this->user = User::factory()->create();
    $this->book = MediaItem::factory()->book()->create(['provider_ref' => '1032534']);
    $this->reader = scrobbleEndpoint($this->user, GenericScrobbleSource::CODE);
});

function reportReading(WebhookEndpoint $reader, string $event, CarbonInterface $at, ?int $page = null): void
{
    test()->postJson(route('webhooks.ingest', ['source' => $reader->source, 'token' => $reader->token]), [
        'event' => $event,
        'media' => ['kind' => 'book', 'ids' => ['hardcover' => 1032534]],
        'occurred_at' => $at->toIso8601String(),
        ...($page === null ? [] : ['amount' => $page]),
    ])->assertAccepted();
}

test('a late reader cannot take back a newer manual drop', function (string $event, ?int $page) {
    app(DropAttempt::class)->execute($this->user, $this->book, WatchedAt::now(), 120);
    $drop = $this->user->plays()->sole();

    reportReading($this->reader, $event, now()->subHour(), $page);

    expect($drop->refresh()->outcome)->toBe(PlayOutcome::Dropped)
        ->and($drop->amount)->toBe(120)
        ->and($this->user->mediaStates()->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->sole()->message)->toBe(DeliveryNote::Superseded->value);
})->with([['pause', 80], ['progress', 320], ['complete', null]]);

test('a late pause cannot undo an intentional correction to an abandoned reading', function () {
    $earlier = now()->subHour();
    app(DropAttempt::class)->execute($this->user, $this->book, WatchedAt::now(), 120);
    $drop = $this->user->plays()->sole();
    app(UpdatePlay::class)->execute($this->user, $drop, PlayCorrection::amount(64));
    reportReading($this->reader, 'pause', $earlier, 80);

    expect($this->user->plays()->sole()->amount)->toBe(64)
        ->and($drop->refresh()->outcome)->toBe(PlayOutcome::Dropped)
        ->and($this->user->mediaStates()->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->sole()->message)->toBe(DeliveryNote::Superseded->value);
});

test('the last page and a completion from two readers count once at the time of reading', function (string $first, string $second) {
    instanceTimezone('Europe/Warsaw');
    $other = scrobbleEndpoint($this->user, GenericScrobbleSource::CODE, ['label' => 'Other reader']);
    $at = now()->subDay();
    reportReading($this->reader, $first, $at, $first === 'progress' ? 320 : null);
    reportReading($other, $second, $at->copy()->utc(), $second === 'progress' ? 320 : null);

    $play = $this->user->plays()->sole();
    expect($play->watched_at->toDateTimeString())->toBe($at->toDateTimeString())
        ->and($play->amount)->toBe(320)
        ->and($this->user->mediaStates()->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->latest('id')->firstOrFail()->message)->toBe(DeliveryNote::AlreadyPlayed->value);
})->with([['progress', 'complete'], ['complete', 'progress']]);

test('a duplicate last page leaves a new reading open until its own completion', function () {
    $other = scrobbleEndpoint($this->user, GenericScrobbleSource::CODE, ['label' => 'Other reader']);
    $at = now()->subHours(ScrobbleDedup::windowHours() + 1);
    reportReading($this->reader, 'complete', $at);
    reportReading($this->reader, 'progress', $at->copy()->addMinute(), 5);
    reportReading($other, 'progress', $at->copy()->addMinutes(2), 320);

    expect($this->user->plays()->count())->toBe(1)
        ->and($this->user->mediaStates()->sole()->progress)->toBe(5);

    reportReading($this->reader, 'progress', now(), 320);
    expect($this->user->plays()->count())->toBe(2)
        ->and($this->user->mediaStates()->exists())->toBeFalse();
});

test('a late reader cannot overwrite newer manual progress', function () {
    app(LogProgress::class)->execute($this->user, $this->book, null, 130);
    reportReading($this->reader, 'pause', now()->subHour(), 80);

    expect($this->user->mediaStates()->sole()->progress)->toBe(130);
});

test('progress reports from an offline reader follow their own clock', function () {
    $at = now()->subDay();
    reportReading($this->reader, 'progress', $at, 80);
    reportReading($this->reader, 'progress', $at->copy()->addHours(2), 120);
    reportReading($this->reader, 'progress', $at->copy()->addHour(), 90);

    $state = $this->user->mediaStates()->sole();
    expect($state->progress)->toBe(120)
        ->and($state->created_at->toDateTimeString())->toBe($at->toDateTimeString())
        ->and($state->updated_at->toDateTimeString())->toBe($at->copy()->addHours(2)->toDateTimeString());
});

test('a reader can resume a drop and continue offline before reporting either page', function () {
    $at = now()->subDay()->toImmutable();
    app(DropAttempt::class)->execute($this->user, $this->book, WatchedAt::at($at), 120);
    reportReading($this->reader, 'progress', $at->addHour(), 130);
    reportReading($this->reader, 'progress', $at->addHours(2), 140);

    $state = $this->user->mediaStates()->sole();
    expect($state->progress)->toBe(140)
        ->and($state->created_at->toDateTimeString())->toBe($at->addHour()->toDateTimeString())
        ->and($this->user->plays()->exists())->toBeFalse();
});
