<?php

use App\Actions\Library\MarkWatched;
use App\Actions\Media\RefreshTitle;
use App\Catalog\TitleStore;
use App\Library\WatchedAt;
use App\Models\Play;
use App\Models\Rating;
use App\Models\User;
use App\Notifications\MediaEventPayload;
use App\Notifications\NotificationCopy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

test('only viewers who finished the withdrawn episode hear once and the link opens the archive', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 2);
    $viewer = User::factory()->create();
    $muted = User::factory()->create(['preferences' => ['notify_removals' => false]]);
    $skipped = User::factory()->create();
    $rated = User::factory()->create();
    $other = User::factory()->create();

    Play::factory()->for($viewer)->for($old, 'mediaItem')->count(2)->create();
    Play::factory()->for($muted)->for($old, 'mediaItem')->create();
    Play::factory()->for($skipped)->for($old, 'mediaItem')->dropped()->create();
    Rating::factory()->for($rated)->for($old, 'mediaItem')->create();
    Play::factory()->for($other)->for(episodeOf($show, 1, 1), 'mediaItem')->create();
    projectEveryLibrary();

    array_pop($seasons[1]['episodes']);
    Cache::flush();
    $refresh = app(RefreshTitle::class);
    expect($refresh->execute($show, 'en'))->toBe(1)
        ->and($refresh->execute($show, 'en'))->toBe(0);
    foreach ([$muted, $skipped, $rated, $other] as $user) {
        expect($user->notifications()->count())->toBe(0);
    }

    $notification = $viewer->notifications()->sole();
    $copy = app(NotificationCopy::class);
    $event = MediaEventPayload::fromStored($notification->data);
    expect($notification->data['event'])->toBe('titles_removed')
        ->and($event->showTitle)->toBe($show->title)
        ->and($event->titles())->toBe([$old->title])
        ->and($copy->title($event, 'pl'))->toContain('Obejrzany odcinek', $show->title)
        ->and($copy->title($event, 'en'))->toContain('A watched episode', $show->title)
        ->and($copy->detail($event, 'pl'))->toBe(['S01E02', $old->title])
        ->and($copy->entry($notification, 'pl')->label)->toBe('Odcinek usunięty u źródła')
        ->and($copy->href($notification->id, $event))->toBe(route('library.archived'));

    $this->actingAs($viewer)->get(route('notifications.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('entries', 1)
            ->where('entries.0.subject', $show->title)
            ->where('entries.0.label', 'Episode removed at source')
            ->where('entries.0.href', route('library.archived'))
            ->where('entries.0.facts', ['S01E02', $old->title]));
    $this->get(route('library.archived'))->assertInertia(fn (Assert $page) => $page
        ->where('parts.0.media.ref', $event->media['ref']));
});

test('a withdrawn season produces one notice per viewer with only the episodes each finished', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $both = apiUser();
    $one = User::factory()->create();
    $watch = app(MarkWatched::class);
    $watch->execute($both, seasonOf($show, 1), WatchedAt::releaseDate());
    $watch->execute($one, episodeOf($show, 1, 2), WatchedAt::releaseDate());

    unset($seasons[1]);
    Cache::flush();
    expect(app(RefreshTitle::class)->execute($show, 'en'))->toBe(2);

    $this->getJson(route('api.v1.notifications.index'))->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.href', route('library.archived'))
        ->assertJsonPath('data.0.facts', ['S01E01', 'S01E02']);

    $event = MediaEventPayload::fromStored($both->notifications()->sole()->data);
    expect(app(NotificationCopy::class)->title($event, 'pl'))->toContain('2 obejrzane odcinki')
        ->and(array_column($one->notifications()->sole()->data['items'], 'number'))->toBe([2]);
});

test('saving a newly listed episode also reports a withdrawal but only after the save commits', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $viewer = User::factory()->create();
    app(MarkWatched::class)->execute($viewer, episodeOf($show, 1, 2), WatchedAt::releaseDate());

    $seasons[1]['episodes'][1] = array_replace($seasons[1]['episodes'][1], [
        'id' => 99993, 'episode_number' => 3, 'name' => 'A new beginning', 'air_date' => '2012-01-03',
    ]);
    Cache::flush();
    $store = app(TitleStore::class);
    DB::beginTransaction();
    try {
        $store->persist('episode', '1399:1:3', 'en');
        expect($viewer->notifications()->exists())->toBeFalse();
    } finally {
        DB::rollBack();
    }

    expect($viewer->notifications()->exists())->toBeFalse();
    $store->persist('episode', '1399:1:3', 'en');
    expect($viewer->notifications()->sole()->data['event'])->toBe('titles_removed');
    app(RefreshTitle::class)->execute($show, 'en');
    expect($viewer->notifications()->count())->toBe(1);
});

test('renumbering and an empty listing stay quiet, a return followed by another withdrawal is news again', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $viewer = User::factory()->create();
    app(MarkWatched::class)->execute($viewer, episodeOf($show, 1, 2), WatchedAt::releaseDate());
    $seasons[1]['episodes'][1]['episode_number'] = 3;
    $renumbered = $seasons[1]['episodes'];
    $missing = [$renumbered[0]];

    foreach ([$renumbered, [], $missing, $missing, $renumbered, $missing] as $i => $listing) {
        $this->travel(1)->minute();
        $seasons[1]['episodes'] = $listing;
        Cache::flush();
        app(RefreshTitle::class)->execute($show, 'en');
        expect($viewer->notifications()->count())->toBe([0, 0, 1, 1, 1, 2][$i]);
    }
});
