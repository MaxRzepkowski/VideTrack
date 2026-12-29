<?php

use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    enableComicsModule();
    $this->reader = apiUser(['read']);
});

test('a printed number can match multiple issues without guessing an edition or loading its covers', function () {
    Http::fake(['*/volume/*' => Http::response(['status_code' => 1, 'results' => [
        'id' => 42, 'name' => 'Signal', 'count_of_issues' => 2,
        'issues' => [
            ['id' => 100, 'issue_number' => '500', 'name' => 'Signal'],
            ['id' => 101, 'issue_number' => '500', 'name' => 'Variant'],
        ],
    ]])]);

    $this->getJson(route('api.v1.media.show', ['type' => 'comic', 'ref' => '42', 'issue_number' => '500']))->assertOk()
        ->assertJsonCount(2, 'meta.issues')
        ->assertJsonPath('meta.issues.0.ref', '42:100')
        ->assertJsonPath('meta.issues.1.ref', '42:101');
    $this->getJson(route('api.v1.media.show', ['type' => 'comic', 'ref' => '42', 'issue_number' => '501']))->assertOk()->assertJsonPath('meta.issues', []);
    $this->getJson(route('api.v1.media.show', ['type' => 'comic', 'ref' => '42']))->assertOk()->assertJsonMissingPath('meta.issues');
    Http::assertSentCount(1);
});

test('issue lookup uses stored numbers on an outage but respects a confirmed change of length', function (?int $count) {
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 1]]);
    MediaItem::factory()->comic()->create([
        'parent_id' => $series->id, 'type' => 'issue', 'number' => 1,
        'provider_ref' => '42:111', 'source_id' => '111', 'metadata' => ['issueNumber' => '500'],
    ]);
    Http::fake(['*/volume/*' => $count === null
        ? Http::response([], 404)
        : Http::response(['status_code' => 1, 'results' => ['id' => 42, 'name' => 'Signal', 'count_of_issues' => $count]])]);

    $this->getJson(route('api.v1.media.show', ['type' => 'comic', 'ref' => '42', 'issue_number' => '500']))->assertOk()
        ->assertJsonPath('meta.fromLibrary', $count === null)
        ->assertJsonCount($count === 2 ? 0 : 1, 'meta.issues')
        ->assertJsonPath('meta.issues.0.ref', $count === 2 ? null : '42:111');
    Http::assertSentCount(1);
})->with([null, 1, 2]);

test('an offline volume without a local index retains its original progress and creates no issue records', function (bool $finished) {
    $volume = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    if ($finished) {
        Play::factory()->for($this->reader)->for($volume, 'mediaItem')->create(['amount' => null]);
    } else {
        MediaUserState::factory()->for($this->reader)->for($volume, 'mediaItem')->create(['status' => 'in_progress', 'progress' => 2]);
    }
    projectLibrary($this->reader);
    Http::fake(['*/volume/*' => Http::response(['status_code' => 102])]);

    $this->getJson(route('api.v1.media.show', ['type' => 'comic', 'ref' => '42', 'issue_number' => '0']))->assertOk()
        ->assertJsonPath('meta.fromLibrary', true)
        ->assertJsonPath('meta.issues', [])
        ->assertJsonPath('data.state.watched', $finished)
        ->assertJsonPath('data.state.watchedEpisodes', $finished ? 4 : 2)
        ->assertJsonPath('data.state.airedEpisodes', 4);
    expect($volume->children()->exists())->toBeFalse();
    Http::assertSentCount(1);
})->with([false, true]);

test('issue lookup rejects a non-comic and invalid printed numbers before calling a provider', function () {
    Http::fake();
    foreach (['movie/42?issue_number=0', 'comic/42?issue_number=', 'comic/42?issue_number[]=1'] as $target) {
        $this->getJson('/api/v1/media/'.$target)->assertUnprocessable()->assertJsonValidationErrors('issue_number');
    }
    Http::assertNothingSent();
});

test('a count from a live provider cannot turn a broken local order into a complete index', function () {
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 1]]);
    MediaItem::factory()->comic()->create([
        'parent_id' => $series->id, 'type' => 'issue', 'number' => 2,
        'provider_ref' => '42:111', 'source_id' => '111', 'metadata' => ['issueNumber' => '500'],
    ]);
    Http::fake(['*/volume/*' => Http::response(['status_code' => 1, 'results' => ['id' => 42, 'name' => 'Signal', 'count_of_issues' => 1]])]);

    $this->getJson(route('api.v1.media.show', ['type' => 'comic', 'ref' => '42', 'issue_number' => '500']))
        ->assertOk()->assertJsonPath('meta.issues', []);
    $this->actingAs($this->reader, 'web')->get(route('title.details', ['type' => 'comic', 'ref' => '42', 'number' => '500']))
        ->assertOk()->assertInertia(fn ($page) => $page->where('issuePage', null));
    Http::assertSentCount(1);
});
