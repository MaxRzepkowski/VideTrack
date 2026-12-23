<?php

namespace App\Support\OpenApi;

use App\Support\WireShapes\WireDescription;
use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\MethodReturnTypeExtension;
use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\NullType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\Union;
use JsonSerializable;
use LogicException;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use Spatie\TypeScriptTransformer\PhpNodes\PhpClassNode;

/**
 * What a class sends, for the API's spec: the `@return array{…}` of the
 * method that writes it (`jsonSerialize()`, a resource's `toArray()`), which
 * PHPStan holds to the body and the front's types come from. Left to itself
 * the generator reads the values of whichever constructor call it met first,
 * calls a number that starts at one a constant and loses a resource inside
 * another.
 */
final readonly class DescribedWireShape implements MethodReturnTypeExtension
{
    private WireDescription $wire;

    public function __construct()
    {
        $this->wire = new WireDescription;
    }

    public function shouldHandle(ObjectType $type): bool
    {
        return str_starts_with($type->name, 'App\\Http\\')
            || (str_starts_with($type->name, 'App\\') && $type->isInstanceOf(JsonSerializable::class));
    }

    public function getMethodReturnType(MethodCallEvent $event): ?Type
    {
        $name = $event->instance->name;

        if (! class_exists($name)) {
            return null;
        }

        $class = PhpClassNode::fromClassString($name);
        $described = $this->wire->returned($class, $event->name);

        // `array` or `mixed` says less than the generator finds in the body itself.
        return $described !== null && $this->isShape($described, $class) ? $this->type($described, $class) : null;
    }

    /** An array shape, by itself or under an alias, or a choice or a sum of several. */
    private function isShape(TypeNode $node, PhpClassNode $class): bool
    {
        $alias = $node instanceof IdentifierTypeNode ? $this->wire->aliases($class)[$node->name] ?? null : null;

        return match (true) {
            $alias !== null => $this->isShape(...$alias),
            $node instanceof UnionTypeNode, $node instanceof IntersectionTypeNode => array_all($node->types, fn (TypeNode $of): bool => $this->isShape($of, $class)),
            default => $node instanceof ArrayShapeNode,
        };
    }

    private function type(TypeNode $node, PhpClassNode $class): Type
    {
        return match (true) {
            $node instanceof NullableTypeNode => Union::wrap([$this->type($node->type, $class), new NullType]),
            $node instanceof UnionTypeNode => Union::wrap(array_map(fn (TypeNode $of): Type => $this->type($of, $class), array_values($node->types))),
            $node instanceof IntersectionTypeNode => $this->merged($node, $class),
            $node instanceof ArrayShapeNode => $this->shape($node, $class),
            $node instanceof GenericTypeNode => $this->generic($node, $class),
            $node instanceof IdentifierTypeNode => $this->named($node, $class),
            default => PhpDocTypeHelper::toType($node),
        };
    }

    private function shape(ArrayShapeNode $node, PhpClassNode $class): KeyedArrayType
    {
        $items = [];

        foreach ($node->items as $item) {
            $key = match (true) {
                $item->keyName === null => null,
                $item->keyName instanceof ConstExprStringNode, $item->keyName instanceof ConstExprIntegerNode => $item->keyName->value,
                default => (string) $item->keyName,
            };

            $items[] = new ArrayItemType_($key, $this->type($item->valueType, $class), $item->optional);
        }

        return new KeyedArrayType($items, unsealed: $node->unsealedType === null
            ? null
            : new ArrayType($this->type($node->unsealedType->valueType, $class), new StringType));
    }

    /** `Bag&array{…}`: the fields of both, as one object. */
    private function merged(IntersectionTypeNode $node, PhpClassNode $class): KeyedArrayType
    {
        $items = [];
        $rest = null;

        foreach ($node->types as $of) {
            $part = $this->type($of, $class);

            if (! $part instanceof KeyedArrayType) {
                throw new LogicException("{$class->getName()} joins [{$of}] to its wire form, which is no array shape.");
            }

            $items = [...$items, ...$part->items];
            $rest ??= $part->unsealed;
        }

        return new KeyedArrayType($items, unsealed: $rest);
    }

    private function generic(GenericTypeNode $node, PhpClassNode $class): Type
    {
        $of = array_map(fn (TypeNode $type): Type => $this->type($type, $class), array_values($node->genericTypes));

        return match ((string) $node->type) {
            'list', 'non-empty-list' => new ArrayType($of[0]),
            'array', 'non-empty-array' => count($of) === 1 ? new ArrayType($of[0]) : new ArrayType($of[1], $of[0]),
            // An enum goes out as its value, which is how the spec writes the enum itself.
            'value-of' => $of[0],
            default => PhpDocTypeHelper::toType($node),
        };
    }

    private function named(IdentifierTypeNode $node, PhpClassNode $class): Type
    {
        $alias = $this->wire->aliases($class)[$node->name] ?? null;

        if ($alias !== null) {
            return $this->type(...$alias);
        }

        $type = PhpDocTypeHelper::toType($node);

        if (! $type instanceof ObjectType || $node->name === 'object') {
            return $type;
        }

        return new ObjectType($this->wire->className($node->name, $class)
            ?? throw new LogicException("{$class->getName()} describes its wire form with [{$node->name}], which is no class."));
    }
}
