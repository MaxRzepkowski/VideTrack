<?php

use App\Support\Sentences;
use Tests\TestCase;

uses(TestCase::class);

test('one sentence is read as it is, more are read one after another in their order', function () {
    expect(Sentences::joined(['Titles refreshed: 1 of 1.']))->toBe('Titles refreshed: 1 of 1.')
        ->and(Sentences::joined(['First.', 'Second.', 'Third.']))->toBe('First. Second. Third.');
});

test('the language decides what stands between two sentences', function () {
    expect(Sentences::joined(['一。', '二。'], 'ja'))->toBe(__('common.two_sentences', ['first' => '一。', 'second' => '二。'], 'ja'));
});
