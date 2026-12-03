<?php

use App\Tasks\Updates\SourceReleases;

test('the repository is read from a GitHub source address, and from no other', function (string $source, ?string $repository) {
    expect((new SourceReleases($source, '0.6.0'))->repository())->toBe($repository);
})->with([
    'the plain address' => ['https://github.com/example/videtrack', 'example/videtrack'],
    'a trailing slash' => ['https://github.com/example/videtrack/', 'example/videtrack'],
    'a clone address' => ['https://github.com/example/video-track.git', 'example/video-track'],
    'dots in the names' => ['https://github.com/ex.ample/videtrack.web', 'ex.ample/videtrack.web'],
    'a page inside it' => ['https://github.com/example/videtrack/tree/main', null],
    'another host' => ['https://git.example.com/example/videtrack', null],
    'plain http' => ['http://github.com/example/videtrack', null],
]);

test('a release is newer only when both it and the running version are version numbers', function (string $tag, string $running, bool $newer) {
    expect((new SourceReleases('https://github.com/example/videtrack', $running))->isNewer($tag))->toBe($newer);
})->with([
    'a minor step' => ['v0.7.0', '0.6.0', true],
    'a capital prefix' => ['V0.6.1', '0.6.0', true],
    'a patch beyond ten' => ['0.6.10', '0.6.9', true],
    'a shorter number' => ['1', '0.9.9', true],
    'the same' => ['v0.6.0', '0.6.0', false],
    'an older one' => ['v0.5.9', '0.6.0', false],
    'a build from source' => ['v0.7.0', 'dev', false],
    'a tag that is no version' => ['nightly', '0.6.0', false],
]);

test('a tag names its version without the prefix, and a tag that is no version as itself', function () {
    $releases = new SourceReleases('https://github.com/example/videtrack', '0.6.0');

    expect($releases->versionOf('v0.7.0'))->toBe('0.7.0')
        ->and($releases->versionOf('nightly'))->toBe('nightly')
        ->and($releases->pageOf('example/videtrack', 'v0.7.0'))->toBe('https://github.com/example/videtrack/releases/tag/v0.7.0');
});

test('only a running version number is a release a newer one can follow', function (string $running, bool $release) {
    expect((new SourceReleases('https://github.com/example/videtrack', $running))->runsRelease())->toBe($release);
})->with([
    'a version' => ['0.6.0', true],
    'a tag' => ['v0.6.0', true],
    'a build from source' => ['dev', false],
]);
