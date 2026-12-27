<?php

use App\Catalog\Creators\CreatorTable;
use App\Enums\FollowMode;
use App\Enums\TaskRunStatus;
use App\Jobs\PrefetchTrending;
use App\Jobs\RefreshCollections;
use App\Jobs\RefreshEntityMetadata;
use App\Jobs\RefreshFollowedCreators;
use App\Jobs\SyncFollowedCreator;
use App\Models\Company;
use App\Models\Follow;
use App\Models\MediaList;
use App\Models\Person;
use App\Models\TaskRun;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/*
 * A provider that asks to be waited out, met by the tasks that ask it item by
 * item: an hour's wait outlasts every run, half a minute's is slept through.
 */

/** TMDB answering "too many requests", to be asked again after $seconds. */
function tmdbAsksToWait(int $seconds): void
{
    Http::fake(['*themoviedb.org/*' => Http::response(['status_message' => 'Over the limit.'], 429, ['Retry-After' => (string) $seconds])]);
}

/** @return list<string> the items TMDB was asked about, by path */
function askedOfTmdb(): array
{
    return Http::recorded()
        ->map(fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_PATH))
        ->unique()
        ->values()
        ->all();
}

function twoFollowedPeople(): void
{
    $user = User::factory()->create();

    foreach (['31', '32'] as $ref) {
        $person = Person::factory()->create(['provider' => 'tmdb', 'provider_ref' => $ref]);
        Follow::factory()->create(['user_id' => $user->id, 'person_id' => $person->id, 'mode' => FollowMode::Follow]);
    }
}

function twoFollowedStudios(): void
{
    $user = User::factory()->create();

    foreach (['31', '32'] as $ref) {
        $studio = Company::factory()->create(['provider' => 'tmdb', 'kind' => 'company', 'provider_ref' => $ref]);
        Follow::factory()->create(['user_id' => $user->id, 'company_id' => $studio->id, 'mode' => FollowMode::Follow]);
    }
}

/** A followed person with three films ahead, a month apart: 701, 702 and 703. */
function followPersonWithThreeFilmsAhead(): User
{
    $user = User::factory()->create();
    $person = Person::factory()->create(['provider' => 'tmdb', 'provider_ref' => '6384']);
    Follow::factory()->create(['user_id' => $user->id, 'person_id' => $person->id, 'mode' => FollowMode::Follow]);

    return $user;
}

/** TMDB serving that person and their films, except the ones in $busy: those ask for an hour's wait. */
function tmdbServesPersonExcept(array &$busy): void
{
    $film = fn (int $id): array => ['id' => $id, 'title' => "Film {$id}", 'release_date' => today()->addMonths($id - 700)->toDateString()];
    $person = jsonFixture('tmdb/person');
    $person['combined_credits'] = [
        'cast' => array_map(fn (int $id): array => [...$film($id), 'media_type' => 'movie', 'character' => 'Neo', 'popularity' => 9.0], [701, 702, 703]),
        'crew' => [],
    ];

    Http::fake(function (Request $request) use (&$busy, $film, $person) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $id = (int) basename($path);

        return match (true) {
            str_contains($path, '/person/') => Http::response($person),
            in_array($id, $busy, true) => Http::response([], 429, ['Retry-After' => '3600']),
            str_contains($path, '/movie/') => Http::response([...jsonFixture('tmdb/movie'), ...$film($id)]),
            default => Http::response([]),
        };
    });
}

test('the second item of a provider that asked for a long wait is not asked about, and the run says so once', function (Closure $twoItems, Closure $run, string $summary) {
    Sleep::fake();
    $twoItems();
    tmdbAsksToWait(3600);

    $run();

    $task = TaskRun::query()->sole();

    expect($task->status)->toBe(TaskRunStatus::Success)
        ->and($task->summary)->toStartWith($summary)
        ->and($task->errors)->toBe(['TMDB: it asked to be waited out, the rest is left for the next run.'])
        ->and(Http::recorded())->toHaveCount(1);
})->with([
    'collections' => [
        fn () => MediaList::factory()->count(2)->sequence(
            ['system_key' => MediaList::collectionKey('tmdb', '41')],
            ['system_key' => MediaList::collectionKey('tmdb', '42')],
        )->create(['user_id' => null]),
        fn () => RefreshCollections::queueTask(),
        'Collections refreshed: 0 of 2',
    ],
    'records of people' => [fn () => twoFollowedPeople(), fn () => RefreshEntityMetadata::queueTask(), 'People and companies refreshed: 0 of 2.'],
    'records of companies' => [fn () => twoFollowedStudios(), fn () => RefreshEntityMetadata::queueTask(), 'People and companies refreshed: 0 of 2.'],
    'followed people' => [fn () => twoFollowedPeople(), fn () => RefreshFollowedCreators::queueTask(CreatorTable::People), 'Followed people checked: 0.'],
    'followed companies' => [fn () => twoFollowedStudios(), fn () => RefreshFollowedCreators::queueTask(CreatorTable::Companies), 'Followed companies checked: 0.'],
    'trending, a language each' => [fn () => User::factory()->create(['locale' => 'pl']), fn () => PrefetchTrending::queueTask(), 'Trending titles prefetched: 0,'],
]);

test('a wait the run can afford is slept through and the item asked again', function () {
    Sleep::fake();
    twoFollowedPeople();
    $waited = false;
    Http::fake(function (Request $request) use (&$waited) {
        if (! $waited) {
            $waited = true;

            return Http::response([], 429, ['Retry-After' => '30']);
        }

        return Http::response([...jsonFixture('tmdb/person'), 'id' => (int) basename((string) parse_url($request->url(), PHP_URL_PATH))]);
    });

    RefreshEntityMetadata::queueTask();

    $task = TaskRun::query()->sole();

    expect($task->summary)->toBe('People and companies refreshed: 2 of 2.')
        ->and($task->errors)->toBeNull();

    Sleep::assertSlept(fn (DateInterval $wait): bool => $wait->s === 30);
});

test('a creator whose titles are half served keeps and announces that half, and the rest once the provider answers', function () {
    Sleep::fake();
    $user = followPersonWithThreeFilmsAhead();
    $busy = [702];
    tmdbServesPersonExcept($busy);
    $announced = fn (): array => $user->notifications()->get()->pluck('data.media.ref')->sort()->values()->all();

    RefreshFollowedCreators::queueTask(CreatorTable::People);

    expect($announced())->toBe(['701'])
        ->and(TaskRun::query()->sole()->errors)->toBe(['TMDB: it asked to be waited out, the rest is left for the next run.'])
        ->and(askedOfTmdb())->not->toContain('/3/movie/703');

    $busy = [];
    $this->travel(1)->days();
    RefreshFollowedCreators::queueTask(CreatorTable::People);

    expect($announced())->toBe(['701', '702', '703'])
        ->and(Follow::query()->where('user_id', $user->id)->whereNotNull('media_item_id')->count())->toBe(3);
});

test('a saga whose new part is not served yet keeps its stored parts and gains the ones served before it', function () {
    Sleep::fake();
    $user = User::factory()->create();
    $parts = [
        ['id' => 701, 'title' => 'Served', 'release_date' => '2027-01-01'],
        ['id' => 702, 'title' => 'Busy', 'release_date' => '2027-02-01'],
        ['id' => 604, 'title' => 'The Matrix Reloaded', 'release_date' => '2027-03-01'],
        ['id' => 703, 'title' => 'After the busy one', 'release_date' => '2027-04-01'],
    ];
    Http::fake([
        '*/movie/701*' => Http::response([...jsonFixture('tmdb/movie'), ...$parts[0]]),
        '*/movie/702*' => Http::response([], 429, ['Retry-After' => '3600']),
        ...matrixSequence($parts),
        ...providerDictionaryFakes(),
    ]);
    $list = openMatrix($user);

    runRefresh();

    expect($list->items()->with('mediaItem')->orderBy('position')->get()->pluck('mediaItem.provider_ref')->all())->toBe(['701', '604'])
        ->and(TaskRun::query()->sole()->errors)->toBe(['TMDB: it asked to be waited out, the rest is left for the next run.'])
        ->and(askedOfTmdb())->toContain('/3/movie/702')
        ->and(askedOfTmdb())->not->toContain('/3/movie/703');
});

test('a creator just followed is left to the daily sweep when the provider asks to wait', function () {
    Sleep::fake();
    Log::spy();
    twoFollowedPeople();
    tmdbAsksToWait(3600);

    SyncFollowedCreator::dispatch(CreatorTable::People, Person::query()->firstOrFail()->id);

    Log::shouldHaveReceived('warning')->once()->with('Followed-creator sync had errors.', [
        'creator' => Person::query()->firstOrFail()->name,
        'errors' => ['TMDB: it asked to be waited out, the rest is left for the next run.'],
    ]);
});
