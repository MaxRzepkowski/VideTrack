<?php

use App\Accounts\Preferences\EpisodeImage;
use App\Accounts\Preferences\UserPreferences;
use App\Support\TypeScript\PreferenceType;
use Spatie\TypeScriptTransformer\PhpNodes\PhpClassNode;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptBoolean;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptGeneric;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptNull;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptNumber;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptReference;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptString;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptUnion;

test('the generated preferences cover exactly the settings the page receives', function () {
    $class = new ReflectionClass(UserPreferences::class);
    $attribute = $class->getAttributes(PreferenceType::class)[0]->newInstance();
    $shape = $attribute->getType(PhpClassNode::fromReflection($class));
    $types = [];
    foreach ($shape->properties as $field) {
        expect($field->isReadonly)->toBeTrue();
        $types[$field->name->name] = $field->type;
    }

    expect(array_keys($types))->toBe(array_keys(UserPreferences::fromStored([])->resolved()))
        ->and($types['calendar_episode_image'])->toEqual(TypeScriptReference::referencingPhpClass(EpisodeImage::class))
        ->and($types['timezone'])->toEqual(new TypeScriptUnion([new TypeScriptString, new TypeScriptNull]))
        ->and($types['spoiler_protection'])->toBeInstanceOf(TypeScriptBoolean::class)
        ->and($types['reading_pace_issues'])->toBeInstanceOf(TypeScriptNumber::class)
        ->and($types[UserPreferences::TYPE_SOURCES])->toBeInstanceOf(TypeScriptGeneric::class)
        ->and($types[UserPreferences::MATURE_CONTENT])->toBeInstanceOf(TypeScriptGeneric::class);
});
