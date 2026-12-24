<?php

use App\Library\MutationKind;
use App\Library\MutationSource;

test('plain kinds carry no code', function () {
    expect(MutationSource::ui()->value())->toBe('ui')
        ->and(MutationSource::ui()->code)->toBeNull()
        ->and(MutationSource::api()->value())->toBe('api');
});

test('parameterized kinds carry their source code', function () {
    expect(MutationSource::import('trakt')->value())->toBe('import:trakt')
        ->and(MutationSource::scrobble('jellyfin')->value())->toBe('scrobble:jellyfin')
        ->and(MutationSource::import('trakt')->code)->toBe('trakt');
});

test('value survives a round trip through fromValue', function (string $value) {
    expect(MutationSource::fromValue($value)->value())->toBe($value);
})->with(['ui', 'api', 'import:trakt', 'scrobble:jellyfin']);

test('rejects values that are not sources', function (string $value) {
    expect(fn () => MutationSource::fromValue($value))->toThrow(InvalidArgumentException::class);
})->with(['sync:trakt', 'import', 'ui:trakt', 'api:mcp', '', 'IMPORT:trakt']);

test('rejects codes outside the lowercase slug format', function (string $code) {
    expect(fn () => MutationSource::import($code))->toThrow(InvalidArgumentException::class);
})->with(['', 'Trakt', 'tra kt', 'trakt:v2', '-trakt']);

test('is() matches the kind and optionally the code', function () {
    $source = MutationSource::scrobble('jellyfin');

    expect($source->is(MutationKind::Scrobble))->toBeTrue()
        ->and($source->is(MutationKind::Scrobble, 'jellyfin'))->toBeTrue()
        ->and($source->is(MutationKind::Scrobble, 'plex'))->toBeFalse()
        ->and($source->is(MutationKind::Import))->toBeFalse()
        ->and(MutationSource::ui()->is(MutationKind::Ui, 'trakt'))->toBeFalse();
});

test('a stored value this version cannot read is no source, rather than an error', function () {
    expect(MutationSource::tryFromValue('scrobble:jellyfin')?->value())->toBe('scrobble:jellyfin')
        ->and(MutationSource::tryFromValue(null))->toBeNull()
        ->and(MutationSource::tryFromValue('carrier-pigeon'))->toBeNull()
        ->and(MutationSource::tryFromValue('import:Not Valid'))->toBeNull();
});

test('a queued copy that names its kind as plain text is read back', function () {
    $source = unserialize('O:26:"App\Library\MutationSource":2:{s:4:"kind";s:6:"import";s:4:"code";s:5:"trakt";}');

    expect($source)->toBeInstanceOf(MutationSource::class)
        ->and($source->value())->toBe('import:trakt')
        ->and($source->is(MutationKind::Import))->toBeTrue();
});
