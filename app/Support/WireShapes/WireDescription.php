<?php

namespace App\Support\WireShapes;

use LogicException;
use PHPStan\PhpDocParser\Ast\NodeTraverser;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use Spatie\TypeScriptTransformer\Actions\FindClassNameFqcnAction;
use Spatie\TypeScriptTransformer\PhpNodes\PhpClassNode;

/**
 * What a class writes about its wire form, read from its doc comments: the
 * `@return` of the method that writes it, the type aliases that names, and
 * what its class names mean in the file that says them. The front's types
 * and the API's spec both read it here. A development tool, like the
 * generators.
 */
final readonly class WireDescription
{
    private Lexer $lexer;

    private PhpDocParser $docs;

    private FindClassNameFqcnAction $classNames;

    public function __construct()
    {
        $config = new ParserConfig(usedAttributes: []);
        $constants = new ConstExprParser($config);
        $this->lexer = new Lexer($config);
        $this->docs = new PhpDocParser($config, new TypeParser($config, $constants), $constants);
        $this->classNames = new FindClassNameFqcnAction;
    }

    /** What a method's doc comment says it returns; null when the class has no such method or leaves it undescribed. */
    public function returned(PhpClassNode $class, string $method): ?TypeNode
    {
        $comment = $class->hasMethod($method) ? $class->getMethod($method)?->getDocComment() : null;

        return $comment === null ? null : (array_values($this->parse($comment)->getReturnTagValues())[0] ?? null)?->type;
    }

    /**
     * The class's own `@phpstan-type`s and the ones it imports, each with the
     * class that declares it.
     *
     * @return array<string, array{TypeNode, PhpClassNode}>
     */
    public function aliases(PhpClassNode $class): array
    {
        $comment = $class->getDocComment();

        if ($comment === null) {
            return [];
        }

        $doc = $this->parse($comment);
        $aliases = [];

        foreach ($doc->getTypeAliasTagValues() as $tag) {
            $aliases[$tag->alias] = [$tag->type, $class];
        }

        foreach ($doc->getTypeAliasImportTagValues() as $import) {
            $from = $import->importedFrom instanceof IdentifierTypeNode
                ? $this->className($import->importedFrom->name, $class)
                : null;

            $aliases[$import->importedAs ?? $import->importedAlias] = $from === null
                ? throw new LogicException("{$class->getName()} imports {$import->importedAlias} from a class that cannot be found.")
                : ($this->aliases(PhpClassNode::fromClassString($from))[$import->importedAlias]
                    ?? throw new LogicException("{$from} has no type alias {$import->importedAlias}."));
        }

        return $aliases;
    }

    /**
     * The class a name in that class's file means.
     *
     * @return class-string|null
     */
    public function className(string $name, PhpClassNode $class): ?string
    {
        $found = $this->classNames->execute($class, $name);

        return $found !== null && class_exists($found) ? $found : null;
    }

    private function parse(string $comment): PhpDocNode
    {
        $doc = $this->docs->parse(new TokenIterator($this->lexer->tokenize($comment)));

        // Rewrites the types inside the comment, in place.
        (new NodeTraverser([new EmptyMapVisitor]))->traverse([$doc]);

        return $doc;
    }
}
