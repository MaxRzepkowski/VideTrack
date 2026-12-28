<?php

use App\Integrations\Import\Data\ImportInput;
use App\Models\ServiceConnection;

test('an uploaded export knows where its file lies', function () {
    expect(ImportInput::file('/tmp/export.csv')->filePath())->toBe('/tmp/export.csv');
});

test('an input that is not a file is not read as one', function (ImportInput $input) {
    expect(fn () => $input->filePath())->toThrow(LogicException::class);
})->with([
    'a filled in form' => fn () => ImportInput::credentials(['username' => 'alex']),
    'a connected account' => fn () => ImportInput::connection(ServiceConnection::factory()->create()),
]);

test('a field left blank reads as blank', function () {
    expect(ImportInput::credentials(['username' => ''])->credential('username'))->toBe('');
});

test('a credential the form never asked for is a mistake in the source, not a blank', function (ImportInput $input) {
    expect(fn () => $input->credential('key'))->toThrow(LogicException::class);
})->with([
    'another field was asked for' => fn () => ImportInput::credentials(['username' => 'alex']),
    'an uploaded file' => fn () => ImportInput::file('/tmp/export.csv'),
]);
