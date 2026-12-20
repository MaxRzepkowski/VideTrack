<?php

use App\Catalog\Creators\SelfAppearance;

test('a language whose words run together takes a whole role as themselves, never a word around it', function (string $locale, string $role, bool $self) {
    expect(SelfAppearance::is($role, [], $locale))->toBe($self);
})->with([
    'the word alone' => ['zh_CN', '本人', true],
    'voicing themselves' => ['zh_CN', '本人（声）', true],
    'inside another word' => ['zh_CN', '日本人', false],
    'a role around it' => ['zh_CN', '日本人游客', false],
    'Japanese, as a role' => ['ja', '本人役', true],
    'Japanese, a tourist' => ['ja', '日本人観光客', false],
    'Korean, as a role' => ['ko', '본인 역', true],
    'Korean, a word around it' => ['ko', '자신감 넘치는 남자', false],
]);
