<?php

use App\Catalog\Data\TitleCredits;
use Illuminate\Support\Facades\Http;

/*
 * A title's cast and crew through the API: the head of it beside the title
 * on request, the whole of it at its own address. Each person carries the
 * address their own titles are read at.
 */

/** The Matrix with a cast longer than the head of credits, out of billing order, and a crew beyond who made it. */
function matrixWithAFullCast(): array
{
    $movie = jsonFixture('tmdb/movie');
    $extra = array_map(fn (int $n): array => ['id' => 9000 + $n, 'name' => "Actor {$n}", 'character' => "Part {$n}", 'order' => $n + 1], range(1, TitleCredits::CAST_SHOWN + 3));
    $movie['credits']['cast'] = [...array_reverse($extra), ...$movie['credits']['cast']];
    $movie['credits']['crew'][] = ['id' => 9500, 'name' => 'A Producer', 'job' => 'Producer', 'department' => 'Production'];

    return $movie;
}

test('a title is read without its credits unless they are asked for', function () {
    Http::fake(['*/movie/603*' => Http::response(matrixWithAFullCast()), ...providerDictionaryFakes()]);
    apiUser(['read']);

    expect($this->getJson('/api/v1/media/movie/603')->assertOk()->json('data'))->not->toHaveKey('credits');
});

test('asked for, a title carries the head of its cast in billing order and the crew that made it', function () {
    Http::fake(['*/movie/603*' => Http::response(matrixWithAFullCast()), ...providerDictionaryFakes()]);
    apiUser(['read']);

    $credits = $this->getJson('/api/v1/media/movie/603?include=credits')->assertOk()->json('data.credits');

    expect($credits['cast'])->toHaveCount(TitleCredits::CAST_SHOWN)
        ->and($credits['cast'][0])->toBe(['provider' => 'tmdb', 'ref' => '6384', 'name' => 'Keanu Reeves', 'department' => 'acting', 'role' => 'Neo', 'episodeCount' => null])
        ->and(array_column($credits['crew'], 'department'))->each->toBeIn(['directing', 'writing'])
        ->and(array_column($credits['crew'], 'ref'))->not->toContain('9500');
});

test('the whole cast and crew come at their own address', function () {
    Http::fake(['*/movie/603*' => Http::response(matrixWithAFullCast()), ...providerDictionaryFakes()]);
    apiUser(['read']);

    $credits = $this->getJson('/api/v1/media/movie/603/credits')->assertOk()->assertJsonPath('meta.fromLibrary', false)->json('data');

    expect($credits['cast'])->toHaveCount(TitleCredits::CAST_SHOWN + 5)
        ->and(array_column($credits['crew'], 'ref'))->toContain('9500');
});

test('something else than credits cannot be included', function () {
    apiUser(['read']);

    $this->getJson('/api/v1/media/movie/603?include=videos')->assertUnprocessable()->assertJsonValidationErrors('include');
    Http::assertNothingSent();
});
