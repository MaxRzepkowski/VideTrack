<?php

use App\Actions\Scrobble\ApplyScrobbleEvent;
use App\Catalog\MediaKind;
use App\Enums\PlayOutcome;
use App\Integrations\Import\Data\ImportPlay;
use App\Integrations\Import\Rows\MediaRow;
use App\Integrations\Scrobble\Data\ScrobbleEvent;
use App\Integrations\Scrobble\DeliveryNote;
use App\Integrations\Scrobble\ScrobbleEventKind;
use App\Library\BackfillOutcome;
use App\Library\MutationContext;
use App\Library\MutationSource;
use App\Library\PlayDatePrecision;
use App\Library\PlayDating;
use App\Library\RecordKind;
use App\Library\ScrobbleDedup;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Support\Payload;
use Carbon\CarbonImmutable;
use Tests\Fakes\FakeImportSource;

/** A finished viewing the library already holds, from $source (null: never kept). */
function heldViewing(User $user, MediaItem $movie, CarbonImmutable $at, ?string $source, PlayOutcome $outcome = PlayOutcome::Completed): void
{
    Play::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'watched_at' => $at, 'source' => $source, 'outcome' => $outcome]);
    projectLibrary($user);
}

dataset('an imported viewing beside one the library holds', function () {
    $own = MutationSource::import(FakeImportSource::CODE)->value();
    $server = MutationSource::scrobble('jellyfin')->value();
    // Hours past the edge of the window, which the config sets once the app is up.
    $inside = -1;
    $outside = 1;
    $viewing = fn (CarbonImmutable $at) => new ImportPlay($at);

    return [
        'another app reported it, hours off' => [$server, $inside, PlayOutcome::Completed, $viewing, 1],
        'a click, hours off' => [MutationSource::ui()->value(), $inside, PlayOutcome::Completed, $viewing, 1],
        'a history that never kept its source' => [null, $inside, PlayOutcome::Completed, $viewing, 1],
        'another source, outside the window' => [$server, $outside, PlayOutcome::Completed, $viewing, 2],
        'the same source, another moment: a rewatch' => [$own, $inside, PlayOutcome::Completed, $viewing, 2],
        'only an abandoned attempt nearby' => [$server, $inside, PlayOutcome::Dropped, $viewing, 2],
        'a restored backup, as it was, though it never kept its own source' => [$server, $inside, PlayOutcome::Completed, fn (CarbonImmutable $at) => new ImportPlay($at, record: RecordKind::Backup), 2],
        'a media server\'s log, beside its own webhook' => [MutationSource::scrobble('tracearr')->value(), $inside, PlayOutcome::Completed, fn (CarbonImmutable $at) => new ImportPlay($at, record: RecordKind::PlaybackLog), 1],
        'a media server\'s log, two sessions of one viewing' => [$own, $inside, PlayOutcome::Completed, fn (CarbonImmutable $at) => new ImportPlay($at, record: RecordKind::PlaybackLog), 1],
    ];
});

test('an imported viewing another source already logged is that viewing', function (?string $heldFrom, int $pastTheEdge, PlayOutcome $heldOutcome, Closure $play, int $plays) {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    $held = CarbonImmutable::parse('2026-03-01 21:00');

    heldViewing($user, $movie, $held, $heldFrom, $heldOutcome);

    runFakeImport($user, [new MediaRow(subjectOf($movie), plays: [$play($held->addHours(ScrobbleDedup::windowHours() + $pastTheEdge))])]);

    expect($user->plays()->count())->toBe($plays);
})->with('an imported viewing beside one the library holds');

test('a media server weighs its own reports too: a stop and the "watched" after it are one viewing', function (?string $heldFrom) {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    $held = CarbonImmutable::parse('2026-03-01 21:00');

    heldViewing($user, $movie, $held, $heldFrom);

    $outcome = app(ApplyScrobbleEvent::class)->execute($user, $movie, new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, [], occurredAt: $held->addMinutes(5)));

    expect($outcome->note)->toBe(DeliveryNote::AlreadyPlayed)
        ->and($user->plays()->count())->toBe(1);
})->with([
    'the same server' => fn () => MutationSource::scrobble('fake')->value(),
    'a click' => fn () => MutationSource::ui()->value(),
    'an import' => fn () => MutationSource::import(FakeImportSource::CODE)->value(),
]);

test('a date that is only the source\'s last activity, or none, says nothing about the moment', function () {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    $held = CarbonImmutable::parse('2026-03-01 21:00');

    heldViewing($user, $movie, $held, MutationSource::scrobble('jellyfin')->value());

    $weigh = fn (?CarbonImmutable $at, PlayDating $dating): bool => app(MutationContext::class)->run(
        MutationSource::import(FakeImportSource::CODE),
        fn (): bool => app(ScrobbleDedup::class)->heldOutcome($user, $movie, $at, $dating, PlayDatePrecision::Exact, PlayOutcome::Completed, RecordKind::History) !== null,
    );

    expect($weigh($held->addHour(), PlayDating::Viewing))->toBeTrue()
        ->and($weigh($held->addHour(), PlayDating::Activity))->toBeFalse()
        ->and($weigh(null, PlayDating::Viewing))->toBeFalse();
});

test('the very moment another source logged is the same entry, which the import completes', function (string $zone, Closure $stamp) {
    instanceTimezone($zone);
    enableMangaModule();

    $manga = MediaItem::factory()->manga()->create();
    $user = User::factory()->create();
    $read = CarbonImmutable::parse('2026-03-01 21:00');

    Play::factory()->create(['user_id' => $user->id, 'media_item_id' => $manga->id, 'watched_at' => $stamp($read), 'source' => MutationSource::scrobble('kavita')->value()]);
    projectLibrary($user);

    runFakeImport($user, [new MediaRow(subjectOf($manga), plays: [new ImportPlay($read, amount: 380)])]);

    expect($user->plays()->sole()->amount)->toBe(380);
})->with([
    'on the instance\'s clock' => ['UTC', fn (CarbonImmutable $at) => $at],
    'on UTC\'s wall clock, the instance elsewhere' => ['Europe/Warsaw', fn (CarbonImmutable $at) => $at->utc()],
]);

test('a viewing held already is the same entry at its very moment, else a duplicate of another record\'s', function (string $zone, Closure $stamp) {
    instanceTimezone($zone);
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    $seen = CarbonImmutable::parse('2026-03-01 21:00');
    heldViewing($user, $movie, $stamp($seen), MutationSource::scrobble('jellyfin')->value());

    $weigh = fn (CarbonImmutable $at, RecordKind $record): ?BackfillOutcome => app(MutationContext::class)->run(
        MutationSource::import(FakeImportSource::CODE),
        fn (): ?BackfillOutcome => app(ScrobbleDedup::class)->heldOutcome($user, $movie, $at, PlayDating::Viewing, PlayDatePrecision::Exact, PlayOutcome::Completed, $record),
    );

    // A history's very moment alone is its own entry, which the import's write finds; a log's is held already.
    expect($weigh($seen, RecordKind::History))->toBeNull()
        ->and($weigh($seen, RecordKind::PlaybackLog))->toBe(BackfillOutcome::Present)
        ->and($weigh($seen->addMinutes(20), RecordKind::History))->toBe(BackfillOutcome::Duplicate)
        ->and($weigh($seen->addMinutes(20), RecordKind::PlaybackLog))->toBe(BackfillOutcome::Duplicate);

    heldViewing($user, $movie, $stamp($seen->addMinutes(20)), MutationSource::scrobble('plex')->value());

    // Both at once: the same entry met again, not a duplicate.
    expect($weigh($seen, RecordKind::History))->toBe(BackfillOutcome::Present);
})->with([
    'on the instance\'s clock' => ['UTC', fn (CarbonImmutable $at) => $at],
    'on UTC\'s wall clock, the instance elsewhere' => ['Europe/Warsaw', fn (CarbonImmutable $at) => $at->utc()],
]);

/** A finished viewing a media server logged, on its own moment. */
function serverViewing(User $user, MediaItem $movie, string $at): void
{
    heldViewing($user, $movie, CarbonImmutable::parse($at), MutationSource::scrobble('jellyfin')->value());
}

test('a viewing known only by its day is the one a server logged that evening, on the user\'s calendar', function (string $userZone, string $logged, string $day, int $plays) {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create(['preferences' => ['timezone' => $userZone]]);
    serverViewing($user, $movie, $logged);

    runFakeImport($user, [new MediaRow(subjectOf($movie), plays: [ImportPlay::onDay(Payload::calendarDay($day))])]);

    expect($user->plays()->count())->toBe($plays);
})->with([
    // 20:00 UTC is 21:00 in Warsaw.
    'that evening' => ['Europe/Warsaw', '2026-03-01 20:00', '2026-03-01', 1],
    'that morning' => ['Europe/Warsaw', '2026-03-01 07:00', '2026-03-01', 1],
    // A film that began that evening ends after midnight.
    'past midnight, after a film begun that evening' => ['Europe/Warsaw', '2026-03-01 23:30', '2026-03-01', 1],
    'the evening before: another viewing' => ['Europe/Warsaw', '2026-03-01 20:00', '2026-03-02', 2],
    'the next evening: another viewing' => ['Europe/Warsaw', '2026-03-02 20:00', '2026-03-01', 2],
    // 18:00 UTC on the 1st is already 03:00 on the 2nd in Tokyo.
    'the user\'s day, not the instance\'s' => ['Asia/Tokyo', '2026-03-01 18:00', '2026-03-02', 1],
]);

test('a server\'s viewing after an imported day joins it, the next evening\'s does not', function () {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    runFakeImport($user, [new MediaRow(subjectOf($movie), plays: [ImportPlay::onDay(Payload::day(2026, 3, 1))])]);

    $complete = fn (string $at): ?DeliveryNote => app(ApplyScrobbleEvent::class)->execute($user, $movie, new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, [], occurredAt: CarbonImmutable::parse($at)))->note;

    expect($complete('2026-03-01 23:30'))->toBe(DeliveryNote::AlreadyPlayed)
        ->and($user->plays()->count())->toBe(1)
        ->and($complete('2026-03-02 20:00'))->not->toBe(DeliveryNote::AlreadyPlayed)
        ->and($user->plays()->count())->toBe(2);
});

test('a history dated by day keeps the day, and meets its own entry again at it', function () {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    $rows = [new MediaRow(subjectOf($movie), plays: [ImportPlay::onDay(Payload::day(2026, 3, 1))])];

    runFakeImport($user, $rows);
    runFakeImport($user, $rows);

    expect($user->plays()->sole()->date_precision)->toBe(PlayDatePrecision::Day);
});

test('a viewing with its hour, or its day, is the one another history dated only by that day', function (string $instanceZone, Closure $play, int $plays) {
    instanceTimezone($instanceZone);
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    Play::factory()->onDay('2026-03-01')->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'source' => MutationSource::import('letterboxd')->value()]);
    projectLibrary($user);

    runFakeImport($user, [new MediaRow(subjectOf($movie), plays: [$play()])]);

    expect($user->plays()->count())->toBe($plays);
})->with([
    // On the instance's clock, as a service's moment is read.
    'that evening' => ['UTC', fn () => new ImportPlay(Payload::instant('2026-03-01T20:00:00Z')), 1],
    'the next evening' => ['UTC', fn () => new ImportPlay(Payload::instant('2026-03-02T20:00:00Z')), 2],
    'that evening, the instance elsewhere' => ['America/New_York', fn () => new ImportPlay(Payload::instant('2026-03-01T20:00:00Z')), 1],
    'the evening before, the instance elsewhere' => ['America/New_York', fn () => new ImportPlay(Payload::instant('2026-02-28T20:00:00Z')), 2],
    'that day, from another history' => ['UTC', fn () => ImportPlay::onDay(Payload::day(2026, 3, 1)), 1],
    'that day, from another history, the instance elsewhere' => ['America/New_York', fn () => ImportPlay::onDay(Payload::day(2026, 3, 1)), 1],
    'the next day, from another history' => ['UTC', fn () => ImportPlay::onDay(Payload::day(2026, 3, 2)), 2],
]);
