<?php

namespace App\Support\TypeScript;

use Attribute;
use BackedEnum;
use Spatie\TypeScriptTransformer\Attributes\TypeScriptTypeAttributeContract;
use Spatie\TypeScriptTransformer\PhpNodes\PhpClassNode;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptArray;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptBoolean;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptGeneric;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptIdentifier;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptNode;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptNull;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptNumber;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptObject;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptProperty;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptReference;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptString;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptUnion;

/** The resolved settings use the same scalar kinds as their defaults. Only sparse maps need a separate shape. */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class PreferenceType implements TypeScriptTypeAttributeContract
{
    /**
     * @param  array<string, bool|int|BackedEnum|null>  $defaults
     * @param  array<string, class-string<BackedEnum>|array{class-string<BackedEnum>, class-string<BackedEnum>}>  $maps  a choice or lists of choices by enum key
     */
    public function __construct(private array $defaults, private array $maps) {}

    public function getType(PhpClassNode $class): TypeScriptObject
    {
        $fields = [];
        foreach ($this->defaults as $key => $default) {
            $type = match (true) {
                is_bool($default) => new TypeScriptBoolean,
                is_int($default) => new TypeScriptNumber,
                $default instanceof BackedEnum => TypeScriptReference::referencingPhpClass($default::class),
                $default === null => new TypeScriptUnion([new TypeScriptString, new TypeScriptNull]),
            };
            $fields[] = new TypeScriptProperty($key, $type, isReadonly: true);
        }

        foreach ($this->maps as $key => $shape) {
            if (is_string($shape)) {
                $value = TypeScriptReference::referencingPhpClass($shape);
            } else {
                [$group, $choice] = $shape;
                $choices = new TypeScriptArray([TypeScriptReference::referencingPhpClass($choice)]);
                $value = self::sparseMap(TypeScriptReference::referencingPhpClass($group), $choices);
            }

            $fields[] = new TypeScriptProperty($key, self::sparseMap(new TypeScriptString, $value), isReadonly: true);
        }

        return new TypeScriptObject($fields);
    }

    private static function sparseMap(TypeScriptNode $key, TypeScriptNode $value): TypeScriptGeneric
    {
        $record = new TypeScriptGeneric(new TypeScriptIdentifier('Record'), [$key, $value]);

        return new TypeScriptGeneric(new TypeScriptIdentifier('Partial'), [$record]);
    }
}
