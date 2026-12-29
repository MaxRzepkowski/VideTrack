<?php

use App\Catalog\ProviderException;
use App\Catalog\Providers\ComicVine\ComicVineProvider;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

test('a series overview costs no edition requests and the clicked link reuses the issue answer on its canonical page', function (int $ttl) {
    enableComicsModule();
    config(['tracker.comicvine.cache.details' => $ttl]);
    $volume = ['id' => 42, 'name' => 'The Signal', 'issues' => [], 'count_of_issues' => 0,
        'description' => '<h3>Collected Editions</h3><ul><li><a href="/book/4000-12/">Part A</a></li><li><a href="/series/4050-85/">Deluxe</a></li></ul>'];
    Http::fake([
        '*/volume/4050-42/*' => Http::response(['status_code' => 1, 'results' => $volume]),
        '*/issue/4000-12/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 12, 'volume' => ['id' => 85], 'character_credits' => [['id' => 7, 'name' => 'Echo']], 'description' => '<p>Part of <a href="/series/4050-42/">The Signal</a>.</p>',
        ]]),
        '*/volume/4050-85/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 85, 'name' => 'Deluxe', 'count_of_issues' => 1, 'issues' => [['id' => 12, 'issue_number' => '1']],
        ]]),
    ]);

    $this->actingAs(User::factory()->create())->get(route('title.details', ['type' => 'comic', 'ref' => 42]))
        ->assertInertia(fn (Assert $page) => $page->where('comic.extra.overviewParts.1.issueId', '12')
            ->where('comic.extra.overviewParts.2.comicRef', '85')->missing('editionCards'));
    Http::assertSentCount(1);

    app()->forgetScopedInstances();
    $this->get(route('issue.link', ['issue' => 12]))->assertInertia(fn (Assert $page) => $page->component('media/IssueDetails')
        ->url(route('issue.details', ['ref' => 85, 'issue' => 12], absolute: false))->where('characterPortraits', [])
        ->where('issue.ref', '85:12')->where('issue.extra.overviewParts.1.comicRef', '42'));
    Http::assertSentCount(3);
})->with([0, 3600]);

test('editorial issue links respect the module boundary', function () {
    $this->actingAs(User::factory()->create())->get(route('issue.link', ['issue' => 12]))->assertNotFound();
    Http::assertNothingSent();
});

test('a broken link never redirects to an unrelated series', function (array $row) {
    enableComicsModule();
    Http::fake(['*/issue/4000-12/*' => Http::response(['status_code' => 1, 'results' => $row])]);
    expect(fn () => app(ComicVineProvider::class)->seriesForIssue('12'))->toThrow(ProviderException::class);
})->with([[['id' => 12]], [['id' => 14, 'volume' => ['id' => 85]]]]);
