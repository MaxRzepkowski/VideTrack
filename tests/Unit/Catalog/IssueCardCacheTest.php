<?php

use App\Catalog\Data\IssuePublication;
use App\Catalog\IssueCardCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Tests\TestCase;

uses(TestCase::class);

test('a local page survives a later successful write and sees newer shared corrections', function (bool $busy) {
    $this->travelTo('2026-10-10 12:00:00');
    Sleep::fake(syncWithCarbon: true);
    $reader = new IssueCardCache;
    $other = new IssueCardCache;
    $first = new IssuePublication('2026-10-11', null, null);
    $corrected = new IssuePublication('2026-10-15', null, null);
    $other->listing('comicvine', '42', ['42:2' => $first], 60);

    $lock = Cache::lock('comicvine:issue-cards:42:lock', 60);
    if ($busy) {
        expect($lock->get())->toBeTrue();
    }
    try {
        $reader->listing('comicvine', '42', ['42:1' => $first], $busy ? 60 : 0);
    } finally {
        $lock->release();
    }
    expect($other->known('comicvine', '42'))->not->toHaveKey('42:1');
    $this->travel(1)->seconds();
    $other->detail('comicvine', '42', '42:3', $first, 60);
    $reader->listing('comicvine', '42', ['42:2' => $corrected], 60);
    $cards = $reader->known('comicvine', '42');
    expect($cards['42:1']->saleDate)->toBe($first->saleDate)
        ->and($cards['42:2']->saleDate)->toBe($corrected->saleDate)
        ->and($cards['42:3']->saleDate)->toBe($first->saleDate);

    $this->travel(1)->seconds();
    $other->listing('comicvine', '42', ['42:1' => $corrected], 60);
    expect($reader->known('comicvine', '42')['42:1']->saleDate)->toBe($corrected->saleDate);

    $this->travel(61)->seconds();
    expect($reader->known('comicvine', '42'))->not->toHaveKey('42:2');
})->with(['lock timeout' => true, 'disabled cache for one page' => false]);
