<?php

use App\Accounts\ProfileField;
use App\Models\User;

test('a profile field reads as nothing while it holds what every account starts with', function (array $attributes, ProfileField $field, string|bool|null $value) {
    expect($field->of(new User($attributes)))->toBe($value);
})->with([
    'no bio' => [['bio' => null], ProfileField::Bio, null],
    'an empty bio' => [['bio' => ''], ProfileField::Bio, null],
    'a bio' => [['bio' => 'Films first.'], ProfileField::Bio, 'Films first.'],
    'no language of its own' => [['locale' => null], ProfileField::Locale, null],
    'a language' => [['locale' => 'pl'], ProfileField::Locale, 'pl'],
    'a public profile' => [['is_private' => false], ProfileField::IsPrivate, null],
    'a private profile' => [['is_private' => true], ProfileField::IsPrivate, true],
]);
