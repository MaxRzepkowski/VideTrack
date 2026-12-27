<?php

namespace App\Support\WireShapes;

use App\Support\JsonMap;
use PHPStan\PhpDocParser\Ast\AbstractNodeVisitor;
use PHPStan\PhpDocParser\Ast\Node;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use stdClass;

/**
 * Takes the bare object an empty map goes out as ({@see JsonMap}) from the
 * choices a description offers: the map beside it says what a client reads.
 */
final class EmptyMapVisitor extends AbstractNodeVisitor
{
    public function leaveNode(Node $node): ?Node
    {
        if (! $node instanceof UnionTypeNode) {
            return null;
        }

        $types = array_values(array_filter($node->types, fn (TypeNode $type): bool => ! $type instanceof IdentifierTypeNode || $type->name !== stdClass::class));

        return count($types) === 1 ? $types[0] : new UnionTypeNode($types);
    }
}
