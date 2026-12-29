<?php

use App\Catalog\Data\IssuePublication;
use App\Catalog\IssueCardCache;
use App\Catalog\ProviderCacheContext;
use App\Catalog\Providers\ComicVine\ComicVineProvider;
use Illuminate\Support\Facades\Http;

test('a later sale date correction reaches the list, index and cached detail without refetching the issue', function () {
    enableComicsModule();
    config(['tracker.comicvine.cache.details' => 86400]);
    $this->travelTo('2026-10-10 15:00:00');
    $issue = ['id' => 2, 'volume' => ['id' => 42]];
    Http::fake([
        '*/volume/4050-42/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 42, 'count_of_issues' => 1, 'issues' => [['id' => 2, 'issue_number' => '2']],
        ]]),
        '*/issue/4000-2/*' => Http::response(['status_code' => 1, 'results' => [
            ...$issue, 'store_date' => '2026-10-11', 'cover_date' => '2026-11-30',
        ]]),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [[
            ...$issue, 'store_date' => '2026-10-15',
        ]]]),
    ]);

    $provider = app(ComicVineProvider::class);
    expect($provider->details('issue', '42:2', 'en')->summary->releaseDate)->toBe('2026-10-11');
    $this->travelTo('2026-10-11 04:00:00');
    $cards = app(ProviderCacheContext::class)->fresh(fn () => $provider->completeIssueCards('42', $provider->issueIndex('42')));
    expect($cards[0]->releaseDate)->toBe('2026-10-15')
        ->and($provider->datedIndex('42')[0]->releaseDate)->toBe('2026-10-15');

    app()->forgetScopedInstances();
    $cached = app(ComicVineProvider::class)->details('issue', '42:2', 'en');
    expect($cached->summary->releaseDate)->toBe('2026-10-15')
        ->and($cached->extra['credits']->saleDate)->toBe('2026-10-15')
        ->and($cached->extra['credits']->coverDate)->toBe('2026-11-30');
    Http::assertSentCount(4);
});

test('a tie favours details, then the most recent nonempty value wins regardless of cache lifetime', function () {
    $cache = app(IssueCardCache::class);
    $read = fn () => $cache->known('comicvine', '42')['42:2'];
    $detail = new IssuePublication('2026-10-11', '2026-11-30', null);
    $listed = new IssuePublication('2026-10-15', null, 'https://example.test/2.jpg');
    $cache->detail('comicvine', '42', '42:2', $detail, 60);
    $cache->listing('comicvine', '42', ['42:2' => $listed], 120);
    expect($read()->releaseDate())->toBe('2026-10-11');

    $this->travel(1)->seconds();
    $cache->listing('comicvine', '42', ['42:2' => $listed], 30);
    expect($read()->releaseDate())->toBe('2026-10-15')->and($read()->coverDate)->toBe('2026-11-30');

    $this->travel(1)->seconds();
    $cache->detail('comicvine', '42', '42:2', $detail, 60);
    expect($read()->releaseDate())->toBe('2026-10-11')->and($read()->posterPath)->toBe($listed->posterPath);

    $this->travel(1)->seconds();
    $cache->listing('comicvine', '42', ['42:2' => new IssuePublication(null, '2026-12-01', null)], 60);
    expect($read()->releaseDate())->toBe('2026-10-11')->and($read()->coverDate)->toBe('2026-12-01');
});
