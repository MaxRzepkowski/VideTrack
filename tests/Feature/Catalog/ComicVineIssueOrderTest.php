<?php

use App\Catalog\ProviderBusy;
use App\Catalog\ProviderCacheContext;
use App\Catalog\ProviderException;
use App\Catalog\ProviderRejected;
use App\Catalog\Providers\ComicVine\ComicVineClient;
use App\Catalog\Providers\ComicVine\ComicVineProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** @param array<int, array<string, mixed>> $pages */
function orderedComicVolume(int $length, array $pages): ComicVineProvider
{
    enableComicsModule();
    Http::fake([
        '*/volume/4050-42/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 42, 'count_of_issues' => $length,
            'issues' => array_map(fn (int $id) => ['id' => $id, 'issue_number' => (string) $id], range(1, $length)),
        ]]),
        '*/issues/*' => function (Request $request) use ($pages) {
            expect($request['filter'])->toBe('volume:42');

            return Http::response($pages[(int) $request['offset']]);
        },
    ]);

    return app(ComicVineProvider::class);
}

/** @param list<int> $ids */
function orderedIssuePage(array $ids): array
{
    return ['status_code' => 1, 'results' => array_map(fn (int $id) => [
        'id' => $id, 'volume' => ['id' => 42],
        'store_date' => $id === 101 ? '2026-03-01' : '2026-01-01',
    ], $ids)];
}

test('a new issue listed last on its volume and first among releases resolves by identity', function () {
    $provider = orderedComicVolume(101, [
        100 => orderedIssuePage([100]),
        0 => orderedIssuePage([101, ...range(1, 99)]),
    ]);
    $lookup = function () use ($provider) {
        $index = $provider->issueIndex('42');
        $cards = $provider->completeIssueCards('42', [$index[100]]);

        expect(array_column($cards, 'ref'))->toBe(['42:101'])
            ->and($cards[0]->releaseDate)->toBe('2026-03-01')
            ->and($provider->datedIndex('42')[100]->releaseDate)->toBe('2026-03-01');
    };

    $lookup();
    $lookup();
    Http::assertSentCount(3);
    app(ProviderCacheContext::class)->fresh($lookup);
    Http::assertSentCount(6);
});

test('a strict subset stops when the requested issues are found and preserves request order', function (bool $moved) {
    $provider = orderedComicVolume(302, [
        300 => orderedIssuePage($moved ? [1, 2] : [302, 301]),
        0 => orderedIssuePage([302, 301, ...range(3, 100)]),
    ]);
    $index = $provider->issueIndex('42');
    $cards = $provider->completeIssueCards('42', [$index[300], $index[301]]);
    expect(array_column($cards, 'ref'))->toBe(['42:301', '42:302']);
    Http::assertSentCount($moved ? 3 : 2);
})->with([true, false]);

test('a failed or untrustworthy issue page never triggers a search through other offsets', function (array $page, string $failure) {
    $provider = orderedComicVolume(102, [100 => $page]);
    $index = $provider->issueIndex('42');
    expect(fn () => $provider->completeIssueCards('42', [$index[100]]))->toThrow($failure);
    Http::assertSentCount(2);
})->with([
    'refused' => [['status_code' => 102], ProviderRejected::class],
    'busy' => [['status_code' => 107], ProviderBusy::class],
    'unavailable' => [['status_code' => 500], ProviderException::class],
    'empty' => [orderedIssuePage([]), ProviderException::class],
    'truncated' => [orderedIssuePage([1]), ProviderException::class],
    'duplicate' => [orderedIssuePage([1, 1]), ProviderException::class],
    'unknown id' => [orderedIssuePage([1, 999]), ProviderException::class],
    'wrong volume' => [['status_code' => 1, 'results' => [
        ['id' => 101, 'volume' => ['id' => 43]], ['id' => 102, 'volume' => ['id' => 42]],
    ]], ProviderException::class],
]);

test('a displaced issue on an already cached page takes no search requests', function () {
    $provider = orderedComicVolume(301, [
        300 => orderedIssuePage([201]),
        200 => orderedIssuePage([301, ...range(202, 300)]),
    ]);
    $index = $provider->issueIndex('42');
    $provider->issueCards('42', [$index[201]]);
    Http::assertSentCount(2);
    $cards = $provider->completeIssueCards('42', [$index[300]]);
    expect(array_column($cards, 'ref'))->toBe(['42:301']);
    Http::assertSentCount(3);
});

test('a displaced issue cannot spend a request after the shared budget is exhausted', function () {
    $provider = orderedComicVolume(101, [100 => orderedIssuePage([100])]);
    bookRateWindow(ComicVineClient::HOURLY_BUDGET, ComicVineClient::RATE_LIMIT_PER_HOUR,
        ComicVineClient::BUDGET_WINDOW_SECONDS, ComicVineClient::RATE_LIMIT_PER_HOUR - 2);

    $index = $provider->issueIndex('42');
    expect(fn () => $provider->completeIssueCards('42', [$index[100]]))->toThrow(ProviderBusy::class);
    Http::assertSentCount(2);
});

test('searching the remaining pages stops at a refusal or a broken answer', function (array $page, string $failure) {
    $provider = orderedComicVolume(301, [
        300 => orderedIssuePage([1]),
        0 => $page,
    ]);
    $index = $provider->issueIndex('42');
    expect(fn () => $provider->completeIssueCards('42', [$index[300]]))->toThrow($failure);
    Http::assertSentCount(3);
})->with([
    'busy' => [['status_code' => 107], ProviderBusy::class],
    'refused' => [['status_code' => 102], ProviderRejected::class],
    'truncated' => [orderedIssuePage([2]), ProviderException::class],
    'repeated issue' => [orderedIssuePage(range(1, 100)), ProviderException::class],
]);
