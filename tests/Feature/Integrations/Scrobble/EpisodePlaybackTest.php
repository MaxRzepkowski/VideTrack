<?php

use App\Actions\Scrobble\ApplyScrobbleEvent;
use App\Catalog\MediaKind;
use App\Integrations\Generic\GenericScrobbleSource;
use App\Integrations\Import\Data\ImportPlay;
use App\Integrations\Import\Data\ImportPlayback;
use App\Integrations\Import\PlaybackStop;
use App\Integrations\Import\Rows\MediaRow;
use App\Integrations\Scrobble\Data\ScrobbleEvent;
use App\Integrations\Scrobble\DeliveryNote;
use App\Integrations\Scrobble\ScrobbleEventKind;
use App\Library\Data\ReportedPlayback;
use App\Library\Playback;
use App\Library\PlaybackCompletion;
use App\Library\PlaybackReports;
use App\Library\RecordKind;
use App\Models\Play;
use App\Models\PlaybackReport;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

test('a late completion leaves another viewing open until the next episode starts', function (string $late) {
    Http::fake([
        '*/tv/1399/season/1/episode/*' => Http::response(jsonFixture('tmdb/episode')),
        '*/tv/1399/season/1*' => Http::response(jsonFixture('tmdb/season')),
        '*/tv/1399*' => tmdbShowAnswer(seasons: [1 => jsonFixture('tmdb/season')]),
        ...providerDictionaryFakes(),
    ]);

    $user = User::factory()->create();
    $tv = scrobbleEndpoint($user, GenericScrobbleSource::CODE, ['label' => 'TV']);
    $send = fn (WebhookEndpoint $device, int $episode, string $event, CarbonImmutable $at, ?int $progress = null) => $this
        ->postJson(route('webhooks.ingest', ['source' => $device->source, 'token' => $device->token]), [
            'event' => $event,
            'media' => ['kind' => 'episode', 'ids' => ['tmdb' => 1399], 'season' => 1, 'episode' => $episode],
            'occurred_at' => $at->toIso8601String(),
            'progress' => $progress,
        ])->assertAccepted();

    $stop = CarbonImmutable::parse('2026-10-10 11:00');
    $previous = $stop->subDay();
    $send($tv, 1, 'complete', $previous);
    $send($tv, 1, 'stop', $stop, config()->integer('tracker.scrobble.next_episode_floor'));

    $at = $previous->addMinute();
    if ($late === 'device') {
        $send(scrobbleEndpoint($user, GenericScrobbleSource::CODE, ['label' => 'Laptop']), 1, 'complete', $at);
        expect(WebhookDelivery::query()->latest('id')->firstOrFail()->message)->toBe(DeliveryNote::AlreadyPlayed->value);
    } elseif ($late === 'import') {
        $episode = $user->plays()->sole()->mediaItem;
        $playback = new ImportPlayback(3600, 3600, $at->subHour(), $at, PlaybackStop::Latest);
        runFakeImport($user, [new MediaRow(subjectOf($episode), plays: [
            new ImportPlay($at, playback: $playback, record: RecordKind::PlaybackLog),
        ])]);
    }

    $send($tv, 2, 'start', $stop->addMinutes(PlaybackCompletion::nextEpisodeMinutes()));
    expect($user->plays()->orderBy('watched_at')->get()->map(fn ($play) => $play->watched_at->toDateTimeString())->all())
        ->toBe([$previous->toDateTimeString(), $stop->toDateTimeString()]);
})->with(['no duplicate', 'device', 'import']);

test('a failed finish can retry without losing the stop or duplicating the viewing', function (string $source) {
    $user = User::factory()->create();
    $episode = episodeOf(showWithRefs('1399', [1 => ['2011-04-17']]), 1, 1);
    $reports = app(PlaybackReports::class);
    $at = CarbonImmutable::parse('2026-10-10 11:00');
    $stop = $at->subMinute();
    $playback = Playback::ofShare(config()->integer('tracker.scrobble.next_episode_floor'), null);
    $open = $reports->record($user, $episode, ReportedPlayback::stoppedShort(null, $stop, $playback, $stop))->openStop;

    // Fail the second write, once the stop has been settled.
    $failOnce = true;
    $interrupt = function () use (&$failOnce, $reports, $open) {
        if ($failOnce) {
            $failOnce = false;
            expect($reports->counted($open))->toBeTrue();
            throw new RuntimeException('Playback storage failed');
        }
    };
    if ($source === 'device') {
        Play::creating($interrupt);
        $event = new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Episode, [], occurredAt: $at);
        $finish = fn () => app(ApplyScrobbleEvent::class)->execute($user, $episode, $event);
    } else {
        PlaybackReport::creating($interrupt);
        $complete = new ImportPlayback(3600, 3600, $at->subHour(), $at, PlaybackStop::Latest);
        $play = new ImportPlay($at, playback: $complete, record: RecordKind::PlaybackLog);
        $finish = fn () => runFakeImport($user, [new MediaRow(subjectOf($episode), plays: [$play])]);
    }

    expect($finish)->toThrow(RuntimeException::class, 'Playback storage failed');
    expect($reports->counted($open))->toBeFalse()
        ->and($user->plays()->exists())->toBeFalse();

    $finish();
    expect($reports->counted($open))->toBeTrue()
        ->and($user->plays()->sole()->watched_at->equalTo($at))->toBeTrue();
})->with(['device', 'import']);
