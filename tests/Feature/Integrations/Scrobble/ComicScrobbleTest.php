<?php

use App\Enums\PlayOutcome;
use App\Integrations\Generic\GenericScrobbleSource;
use App\Integrations\Scrobble\DeliveryNote;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    enableComicsModule();
    Http::fake();
    $this->user = User::factory()->create();
    $this->series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 3]]);
    $this->reader = scrobbleEndpoint($this->user, GenericScrobbleSource::CODE);
});

function reportVolume(WebhookEndpoint $reader, string $event, array $fields = []): void
{
    test()->postJson(route('webhooks.ingest', ['source' => $reader->source, 'token' => $reader->token]), [
        'event' => $event,
        'media' => ['kind' => 'comic', 'ids' => ['comicvine' => 42]],
        'occurred_at' => now()->toIso8601String(),
        ...$fields,
    ])->assertAccepted();
}

test('a volume report completes the old counter once without fabricating dated issues', function (string $event, array $fields) {
    reportVolume($this->reader, 'progress', ['progress' => 99]);
    expect($this->user->mediaStates()->sole()->progress)->toBe(2);
    $this->travel(1)->hours();
    reportVolume($this->reader, $event, $fields);
    reportVolume(scrobbleEndpoint($this->user, GenericScrobbleSource::CODE, ['label' => 'Other reader']), 'complete');

    $play = $this->user->plays()->sole();
    expect($play->media_item_id)->toBe($this->series->id)
        ->and($play->amount)->toBe(3)
        ->and($play->watched_at->equalTo(now()->startOfSecond()))->toBeTrue()
        ->and($this->user->mediaStates()->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->latest('id')->firstOrFail()->message)->toBe(DeliveryNote::AlreadyPlayed->value);
    Http::assertNothingSent();
})->with([['complete', []], ['progress', ['amount' => 3]], ['stop', ['progress' => 100]]]);

test('a volume report never fills gaps in an individual reading history', function (string $event, array $fields, PlayOutcome $outcome) {
    $issues = collect([499, 500, 501])->map(fn (int $number, int $index) => MediaItem::factory()->comic()->create([
        'type' => 'issue', 'parent_id' => $this->series->id, 'provider_ref' => '42:'.(100 + $index),
        'number' => $index + 1, 'metadata' => ['issueNumber' => (string) $number],
    ]));
    $play = Play::factory()->create([
        'user_id' => $this->user->id, 'media_item_id' => $issues[1]->id,
        'outcome' => $outcome, 'watched_at' => now()->subDay(),
    ]);
    projectLibrary($this->user);

    reportVolume($this->reader, $event, $fields);

    expect(WebhookDelivery::query()->sole()->message)->toBe(DeliveryNote::Superseded->value)
        ->and($this->user->plays()->sole()->id)->toBe($play->id)
        ->and($play->refresh()->outcome)->toBe($outcome)
        ->and($this->user->mediaStates()->exists())->toBeFalse();
    Http::assertNothingSent();
})->with([['progress', ['amount' => 2]], ['pause', ['progress' => 100]], ['complete', []]])
    ->with([PlayOutcome::Completed, PlayOutcome::Dropped]);

test('a volume completion with no known issue count leaves the library untouched', function () {
    $this->series->update(['metadata' => []]);
    reportVolume($this->reader, 'complete');

    expect(WebhookDelivery::query()->sole()->message)->toBe(DeliveryNote::KindNotActionable->value)
        ->and($this->user->plays()->exists())->toBeFalse()
        ->and($this->user->mediaStates()->exists())->toBeFalse();
    Http::assertNothingSent();
});
