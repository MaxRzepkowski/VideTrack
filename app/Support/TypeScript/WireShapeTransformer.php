<?php

namespace App\Support\TypeScript;

use App\Support\WireShapes\WireDescription;
use JsonSerializable;
use LogicException;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use Spatie\TypeScriptTransformer\Data\TransformationContext;
use Spatie\TypeScriptTransformer\PhpNodes\PhpClassNode;
use Spatie\TypeScriptTransformer\Transformers\AttributedClassTransformer;
use Spatie\TypeScriptTransformer\TypeResolvers\Data\ParsedClass;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptNode;

/**
 * A class that writes its own wire form reaches the front as that form: the
 * `@return array{…}` of its `jsonSerialize()`, not its properties, which
 * describe the PHP object rather than what a page receives. PHPStan holds
 * the description to the method's body, so the generated type follows what
 * is sent. A marked class without the description fails the generation
 * instead of producing a type that only looks right.
 */
final class WireShapeTransformer extends AttributedClassTransformer
{
    private readonly WireShapeTranspiler $wire;

    private readonly WireDescription $description;

    public function __construct()
    {
        parent::__construct();

        $this->wire = new WireShapeTranspiler;
        $this->description = new WireDescription;
    }

    protected function shouldTransform(PhpClassNode $phpClassNode): bool
    {
        return parent::shouldTransform($phpClassNode) && $phpClassNode->implementsInterface(JsonSerializable::class);
    }

    protected function getTypeScriptNode(
        PhpClassNode $phpClassNode,
        TransformationContext $context,
        ?ParsedClass $parsedClass = null,
    ): TypeScriptNode {
        $shape = $this->description->returned($phpClassNode, 'jsonSerialize');

        if (! $shape instanceof ArrayShapeNode) {
            throw new LogicException("{$phpClassNode->getName()}::jsonSerialize() must describe what it sends as `@return array{…}`.");
        }

        return $this->wire->shape($shape, $phpClassNode, $this->description->aliases(...));
    }
}
