<?php

use App\Actions\Library\SyncListMembership;
use App\Actions\Media\RefreshTitle;
use App\Catalog\DatePrecision;
use App\Catalog\ProviderCacheContext;
use App\Catalog\TitleStore;
use App\Models\MediaItem;
use App\Models\User;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;
use App\Notifications\NotificationCopy;
use App\Tracking\EpisodeMoves;
use App\Tracking\MetadataChanges;

/**
 * What a refresh of `$show` says of its episodes once `$change` has landed on them.
 *
 * @param  Closure(): void  $change
 */
function episodeNews(MediaItem $show, Closure $change): ?MediaEventPayload
{
    $moves = app(EpisodeMoves::class);
    $before = $moves->window($show->refresh());
    $change();
    $news = $moves->changes($show->refresh(), $before);
    $moves->noteUndated($show, $before);

    return $news;
}

/** What a refresh that changed nothing says: an undated episode waiting for its confirmation. */
function quietRefreshNews(MediaItem $show): ?MediaEventPayload
{
    return episodeNews($show, fn () => null);
}

function moveEpisode(MediaItem $show, int $season, int $number, ?string $date): void
{
    episodeOf($show, $season, $number)->update(['release_date' => $date]);
}

test('an episode moved to another day still ahead is news, with the day it had and the one it has', function () {
    $show = makeShowTree([1 => ['2026-10-01', '2026-10-17', '2026-10-24']]);
    $show->update(['title' => 'Severance']);

    $news = episodeNews($show, fn () => moveEpisode($show, 1, 2, '2026-10-31'));
    $copy = app(NotificationCopy::class);

    expect($news?->type)->toBe(MediaEventType::EpisodesMoved)
        ->and($news?->oldDate)->toBe('2026-10-17')
        ->and($news?->date)->toBe('2026-10-31')
        ->and($news?->listsSeveral())->toBeFalse()
        ->and($copy->title($news, 'en'))->toBe('New air date for an episode of Severance')
        ->and($copy->detail($news, 'en'))->toBe(['S01E02', 'October 17, 2026 → October 31, 2026'])
        ->and($copy->title($news, 'pl'))->toBe('Nowa data odcinka Severance')
        ->and($copy->digestParts($news, 'pl', 'Europe/Warsaw'))->toBe(['subject' => 'Severance', 'label' => 'S01E02 przesunięty', 'meta' => '17 października 2026 → 31 października 2026']);
});

test('a move earlier is news while the new day is still ahead, a move into the past is the catalogue catching up', function () {
    $show = makeShowTree([1 => ['2026-10-24', '2026-10-31']]);

    expect(episodeNews($show, fn () => moveEpisode($show, 1, 1, '2026-10-10'))?->date)->toBe('2026-10-10')
        ->and(episodeNews($show, fn () => moveEpisode($show, 1, 2, '2026-10-09')))->toBeNull();
});

test('only the coming weeks are watched, but a watched episode moved beyond them is still news', function () {
    $farOff = today()->addDays(EpisodeMoves::WINDOW_DAYS + 1)->toDateString();
    $show = makeShowTree([1 => ['2026-10-20', $farOff]]);

    expect(episodeNews($show, fn () => moveEpisode($show, 1, 2, today()->addDays(EpisodeMoves::WINDOW_DAYS + 20)->toDateString())))->toBeNull()
        ->and(episodeNews($show, fn () => moveEpisode($show, 1, 1, $farOff))?->date)->toBe($farOff);
});

test('a show with a long run of coming episodes has only its earliest watched', function () {
    $days = array_map(fn (int $day): string => today()->addDays($day)->toDateString(), range(1, EpisodeMoves::MAX_EPISODES + 1));
    $show = makeShowTree([1 => $days]);

    expect(app(EpisodeMoves::class)->window($show)?->days)->toHaveCount(EpisodeMoves::MAX_EPISODES)
        ->and(episodeNews($show, fn () => moveEpisode($show, 1, EpisodeMoves::MAX_EPISODES + 1, today()->addDays(EpisodeMoves::WINDOW_DAYS - 1)->toDateString())))->toBeNull();
});

test('an episode known only to its month has no day to move from', function () {
    $show = makeShowTree([1 => ['2026-11-30']]);
    episodeOf($show, 1, 1)->update(['release_date_precision' => DatePrecision::Month]);

    expect(app(EpisodeMoves::class)->window($show)?->days)->toBe([])
        ->and(episodeNews($show, fn () => moveEpisode($show, 1, 1, '2026-10-20')))->toBeNull();
});

test('a specials episode moving is not news', function () {
    $show = makeShowTree([0 => ['2026-10-20'], 1 => ['2026-10-01']]);

    expect(episodeNews($show, fn () => moveEpisode($show, 0, 1, '2026-10-27')))->toBeNull();
});

test('an episode found without its date is told of as pulled only when a later refresh still finds it so', function () {
    $show = makeShowTree([1 => ['2026-10-20']]);
    // The first refresh finds the date gone: noted, nothing said.
    expect(episodeNews($show, fn () => moveEpisode($show, 1, 1, null)))->toBeNull();

    // A second look the same morning is not yet a later refresh.
    $this->travel(EpisodeMoves::CONFIRM_AFTER_HOURS - 1)->hours();
    expect(quietRefreshNews($show))->toBeNull();

    // The next day's refresh still finds no date.
    $this->travel(2)->hours();
    $news = quietRefreshNews($show);
    $copy = app(NotificationCopy::class);

    expect($news?->oldDate)->toBe('2026-10-20')
        ->and($news?->date)->toBeNull()
        ->and($copy->title($news, 'en'))->toBe('An episode of '.$show->title.' was pulled from the schedule')
        ->and($copy->digestParts($news, 'en', 'Europe/Warsaw'))->toBe(['subject' => $show->title, 'label' => 'S01E01 pulled from the schedule', 'meta' => 'October 20, 2026 → no date'])
        // Said once.
        ->and(quietRefreshNews($show))->toBeNull();
});

test('an episode that lost its date for a day and came back is a move only when it came back on another day', function () {
    $show = makeShowTree([1 => ['2026-10-20', '2026-10-27']]);

    episodeNews($show, function () use ($show) {
        moveEpisode($show, 1, 1, null);
        moveEpisode($show, 1, 2, null);
    });

    $this->travel(1)->day();
    $news = episodeNews($show, function () use ($show) {
        moveEpisode($show, 1, 1, '2026-10-20');
        moveEpisode($show, 1, 2, '2026-11-03');
    });

    expect($news?->oldDate)->toBe('2026-10-27')
        ->and($news?->date)->toBe('2026-11-03')
        ->and(quietRefreshNews($show))->toBeNull();
});

test('several episodes moved by one refresh are one piece of news, each with its new day', function () {
    $show = makeShowTree([1 => ['2026-10-13', '2026-10-20', '2026-10-27', '2026-11-03', '2026-11-10']]);
    $show->update(['title' => 'Severance']);

    $news = episodeNews($show, function () use ($show) {
        foreach ([[2, '2026-10-27'], [3, '2026-11-03'], [4, '2026-11-10'], [5, null]] as [$number, $date]) {
            moveEpisode($show, 1, $number, $date);
        }
    });
    $copy = app(NotificationCopy::class);

    // The undated one waits for a later refresh; the three moved make one event.
    expect($news?->listsSeveral())->toBeTrue()
        ->and($news?->titles())->toHaveCount(3)
        ->and($copy->title($news, 'en'))->toBe('3 episodes of Severance changed their dates')
        ->and($copy->title($news, 'pl'))->toBe('3 odcinki Severance zmieniły daty')
        ->and($copy->detail($news, 'en'))->toBe(['S01E02: October 27, 2026', 'S01E03: November 3, 2026', 'S01E04: November 10, 2026'])
        ->and($copy->digestParts($news, 'en', 'Europe/Warsaw')['label'])->toBe('3 episodes changed their dates');

    // A fourth makes the list run on.
    $this->travel(1)->day();
    $more = episodeNews($show, function () use ($show) {
        foreach ([1 => '2026-10-14', 2 => '2026-10-28', 3 => '2026-11-04'] as $number => $date) {
            moveEpisode($show, 1, $number, $date);
        }
    });

    expect($more?->titles())->toHaveCount(4)
        ->and($copy->detail($more, 'en'))->toBe(['S01E01: October 14, 2026', 'S01E02: October 28, 2026', 'S01E03: November 4, 2026', '1 more'])
        ->and($copy->detail($more, 'en'))->not->toContain('S01E05: no date');
});

test('the same move said twice in a week keys the same, another move keys apart', function () {
    $show = makeShowTree([1 => ['2026-10-20']]);

    $first = episodeNews($show, fn () => moveEpisode($show, 1, 1, '2026-10-27'));
    episodeNews($show, fn () => moveEpisode($show, 1, 1, '2026-10-20'));
    $again = episodeNews($show, fn () => moveEpisode($show, 1, 1, '2026-10-27'));
    $other = episodeNews($show, fn () => moveEpisode($show, 1, 1, '2026-11-03'));

    expect($again?->key)->toBe($first?->key)
        ->and($other?->key)->not->toBe($first?->key);
});

test('a refresh reports moved episodes beside its other news, and either the date-change or the new-episode switch silences them', function () {
    $show = makeShowTree([1 => ['2026-10-20']]);
    $detect = app(MetadataChanges::class);
    $before = $detect->snapshot($show->refresh());

    moveEpisode($show, 1, 1, '2026-10-27');
    $events = $detect->diff($show->refresh(), $before);

    expect(array_map(fn (MediaEventPayload $event): ?MediaEventType => $event->type, $events))->toBe([MediaEventType::EpisodesMoved])
        ->and($events[0]->wantedBy(User::factory()->create()))->toBeTrue()
        ->and($events[0]->wantedBy(User::factory()->create(['preferences' => ['notify_date_changes' => false]])))->toBeFalse()
        ->and($events[0]->wantedBy(User::factory()->create(['preferences' => ['notify_episodes' => false]])))->toBeFalse();
});

test('a title without episodes has nothing to watch', function () {
    $movie = MediaItem::factory()->movie()->create(['release_date' => '2026-11-01']);

    expect(app(EpisodeMoves::class)->window($movie))->toBeNull()
        ->and(app(EpisodeMoves::class)->changes($movie, null))->toBeNull();
});

test('refreshing a show twice a day apart tells those tracking it of an episode the provider pulled', function () {
    $season1 = jsonFixture('tmdb/season');
    $season1['episodes'][1]['air_date'] = '2026-10-25';
    fakeShowWithSeason1($season1);
    $show = app(TitleStore::class)->persist('show', '1399', 'en');
    $user = User::factory()->create();
    app(SyncListMembership::class)->execute($user, $show, [$user->watchlist()->id]);

    // Fresh answers from the provider, the rest of the cache as it is.
    $refresh = fn () => app(ProviderCacheContext::class)->fresh(fn () => app(RefreshTitle::class)->execute($show->refresh(), 'en'));

    $season1['episodes'][1]['air_date'] = null;
    $refresh();
    $this->travel(1)->day();
    $refresh();
    $refresh();

    $news = $user->notifications()->get()->map(fn ($notification): MediaEventPayload => MediaEventPayload::fromStored($notification->data));

    expect($news)->toHaveCount(1)
        ->and($news[0]->type)->toBe(MediaEventType::EpisodesMoved)
        ->and($news[0]->oldDate)->toBe('2026-10-25')
        ->and($news[0]->date)->toBeNull();
});
