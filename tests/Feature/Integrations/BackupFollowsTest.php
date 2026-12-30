<?php

use App\Models\Company;
use App\Models\Follow;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('a backup keeps manual bells and every mute even when several creators back a title', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create();
    $company = Company::factory()->create();
    $collection = MediaList::factory()->collection('tmdb', '42')->create();
    $titles = MediaItem::factory()->movie()->count(5)->create();
    $bell = fn (int $index) => Follow::factory()->for($user)->for($titles[$index], 'mediaItem');

    $bell(0)->create();
    $bell(1)->create()->viaPeople()->attach($person);
    $bell(2)->muted()->create();
    $automatic = $bell(3)->create();
    $muted = $bell(4)->muted()->create();
    foreach ([$automatic, $muted] as $supported) {
        $supported->viaPeople()->attach($person);
        $supported->viaCompanies()->attach($company);
        $supported->viaLists()->attach($collection);
    }
    Follow::factory()->muted()->for($titles[1], 'mediaItem')->create();

    $backup = backupOf($user);
    expect(array_column($backup['follows'], 'ref'))->toBe([$titles[0]->provider_ref, $titles[2]->provider_ref, $titles[4]->provider_ref])
        ->and(array_column($backup['follows'], 'mode'))->toBe(['follow', 'mute', 'mute'])
        ->and(backupOf($user))->toBe($backup);
});

test('exporting more bells on the same kinds of targets takes no extra queries within a page', function () {
    $user = User::factory()->create();
    $measure = function () use ($user) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $backup = backupOf($user);

            return [$backup['follows'], count(DB::getQueryLog())];
        } finally {
            DB::disableQueryLog();
        }
    };

    Follow::factory()->for($user)->create();
    [$one, $queries] = $measure();
    Follow::factory()->for($user)->count(12)->create();
    [$many, $moreQueries] = $measure();

    expect($one)->toHaveCount(1)
        ->and($many)->toHaveCount(13)
        ->and($many[0])->toBe($one[0])
        ->and($moreQueries)->toBe($queries);
});
