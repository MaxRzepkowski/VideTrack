<?php

use App\Library\ListFileFormat;
use App\Models\Company;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\Person;
use App\Models\User;

function listDownload(MediaList $list, ListFileFormat $format, array $query = []): string
{
    return route('lists.download', ['list' => $list->id, 'format' => $format->value, ...$query]);
}

test('a list as text gives a position per line: a title with its year, an episode and a season under their show, a creator alone', function () {
    $user = User::factory()->create();
    $list = MediaList::factory()->for($user)->create();
    $show = MediaItem::factory()->show()->create(['title' => 'Breaking Bad']);
    $season = MediaItem::factory()->season($show, 5)->create(['title' => 'Season 5', 'year' => 2012]);
    $episode = MediaItem::factory()->episode($season, 14)->create(['title' => 'Ozymandias', 'year' => 2013]);

    placeOnList($list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => 'The Matrix', 'year' => 1999])->id]);
    placeOnList($list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => 'Untitled Sequel', 'year' => null])->id]);
    placeOnList($list, ['media_item_id' => $episode->id]);
    placeOnList($list, ['media_item_id' => $season->id]);
    placeOnList($list, ['person_id' => Person::factory()->create(['name' => 'Lana Wachowski'])->id]);
    placeOnList($list, ['company_id' => Company::factory()->create(['name' => 'Warner Bros.'])->id]);

    $response = $this->actingAs($user)->get(listDownload($list, ListFileFormat::Text));

    $response->assertOk()->assertHeader('Content-Type', ListFileFormat::Text->contentType());
    expect($response->streamedContent())->toBe(
        "The Matrix (1999)\nUntitled Sequel\nBreaking Bad – S05E14 – Ozymandias (2013)\nBreaking Bad – Season 5 (2012)\nLana Wachowski\nWarner Bros.\n",
    );
});

test('a list as a spreadsheet gives a header and a row per position, with the ids it is known by', function () {
    $user = User::factory()->create();
    $list = MediaList::factory()->for($user)->create();
    $film = MediaItem::factory()->movie()->create(['title' => 'Crouching Tiger, "Hidden" Dragon', 'year' => 2000, 'provider_ref' => '146', 'metadata' => ['imdbId' => 'tt0190332']]);
    $person = Person::factory()->create(['name' => 'Lana Wachowski', 'provider' => 'tmdb', 'provider_ref' => '9340']);

    placeOnList($list, ['media_item_id' => $film->id]);
    placeOnList($list, ['person_id' => $person->id]);

    expect($this->actingAs($user)->get(listDownload($list, ListFileFormat::Csv))->streamedContent())->toBe(
        "\u{FEFF}title,year,type,provider,ref,imdb_id,id\n\"Crouching Tiger, \"\"Hidden\"\" Dragon\",2000,movie,tmdb,146,tt0190332,{$film->id}\n\"Lana Wachowski\",,person,tmdb,9340,,\n",
    );
});

test('the file holds what the page shows: its search and its sort, every page of them', function () {
    $user = User::factory()->create();
    $list = MediaList::factory()->for($user)->create();

    foreach (['Alien', 'Aliens', 'Heat'] as $title) {
        placeOnList($list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => $title, 'year' => null])->id]);
    }

    $response = $this->actingAs($user)->get(listDownload($list, ListFileFormat::Text, ['q' => 'alien', 'sort' => 'az', 'dir' => 'desc']));

    expect($response->streamedContent())->toBe("Aliens\nAlien\n");
});

test('the file is named after the list, without what a file name cannot hold', function () {
    $user = User::factory()->create();

    $named = MediaList::factory()->for($user)->create(['title' => 'Films: 2024/2025?']);
    $blank = MediaList::factory()->for($user)->create(['title' => '...']);

    expect($this->actingAs($user)->get(listDownload($named, ListFileFormat::Text))->headers->get('Content-Disposition'))->toContain('Films 20242025.txt')
        ->and($this->actingAs($user)->get(listDownload($blank, ListFileFormat::Csv))->headers->get('Content-Disposition'))->toContain(trans('lists.file_name_fallback').'.csv');
});

test('someone else\'s private list does not download', function () {
    $list = MediaList::factory()->for(User::factory()->create())->create(['is_public' => false]);

    $this->actingAs(User::factory()->create())->get(listDownload($list, ListFileFormat::Text))->assertNotFound();
});
