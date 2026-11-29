<?php

declare(strict_types=1);

namespace Runio\Review;

use PhpParser\Error;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * The public names of a library, read from the text of its files. Nothing of the library is loaded or run.
 *
 * Public is every function, and every class with its public members. Whatever its comment marks "@internal"
 * is not public. A name is written without the namespace of the library in front.
 */
final class Surface
{
    /** @param array<string, array<string, mixed>> $entries */
    private function __construct(private readonly array $entries)
    {
    }

    /**
     * @param array<string, string> $sources the path of each file and its PHP source
     * @param string                $namespace the namespace of the library, such as "Runio\ScriptUi"
     */
    public static function of(array $sources, string $namespace): self
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $printer = new Standard();
        $finder = new NodeFinder();
        $prefix = trim($namespace, '\\') . '\\';
        $entries = [];

        foreach ($sources as $path => $source) {
            try {
                $statements = $parser->parse($source) ?? [];
            } catch (Error $error) {
                throw new Unreadable($path . ' cannot be read as PHP: ' . $error->getMessage(), 0, $error);
            }
            $statements = (new NodeTraverser(new NameResolver()))->traverse($statements);

            foreach ($finder->findInstanceOf($statements, Stmt\Function_::class) as $function) {
                if (!self::internal($function)) {
                    $entries[self::short((string) $function->namespacedName, $prefix)] = self::callable('function', $function, $printer);
                }
            }
            foreach ($finder->findInstanceOf($statements, Stmt\ClassLike::class) as $class) {
                if ($class->name !== null && !self::internal($class)) {
                    $entries += self::members(self::short((string) $class->namespacedName, $prefix), $class, $printer);
                }
            }
        }
        ksort($entries, SORT_STRING);

        return new self($entries);
    }

    /**
     * Every public name with what is known of it. The key is the name: "text", "Upload", "Upload::rows",
     * "Upload::$name", "Upload::LARGEST".
     *
     * @return array<string, array<string, mixed>>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @return array<string, array<string, mixed>> */
    private static function members(string $name, Stmt\ClassLike $class, Standard $printer): array
    {
        $kind = match (true) {
            $class instanceof Stmt\Interface_ => 'interface',
            $class instanceof Stmt\Enum_ => 'enum',
            $class instanceof Stmt\Trait_ => 'trait',
            default => 'class',
        };
        $everyPropertyIsReadonly = $class instanceof Stmt\Class_ && $class->isReadonly();
        $entries = [$name => ['kind' => $kind]];

        foreach ($class->getConstants() as $constants) {
            if ($constants->isPublic() && !self::internal($constants)) {
                foreach ($constants->consts as $constant) {
                    $entries[$name . '::' . $constant->name->toString()] = ['kind' => 'constant'];
                }
            }
        }
        foreach ($class->stmts as $statement) {
            if ($statement instanceof Stmt\EnumCase) {
                $entries[$name . '::' . $statement->name->toString()] = ['kind' => 'case'];
            }
        }
        foreach ($class->getProperties() as $property) {
            if ($property->isPublic() && !self::internal($property)) {
                foreach ($property->props as $one) {
                    $entries[$name . '::$' . $one->name->toString()] = [
                        'kind' => 'property',
                        'type' => self::type($property->type),
                        'readonly' => $everyPropertyIsReadonly || $property->isReadonly(),
                        'static' => $property->isStatic(),
                    ];
                }
            }
        }
        foreach ($class->getMethods() as $method) {
            if ($method->name->toLowerString() === '__construct') {
                // A constructor that is internal still gives the class its public properties.
                foreach ($method->params as $parameter) {
                    $hidden = ($parameter->flags & (Modifiers::PRIVATE | Modifiers::PROTECTED)) !== 0;
                    if ($parameter->flags !== 0 && !$hidden && $parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                        $entries[$name . '::$' . $parameter->var->name] = [
                            'kind' => 'property',
                            'type' => self::type($parameter->type),
                            'readonly' => $everyPropertyIsReadonly || ($parameter->flags & Modifiers::READONLY) !== 0,
                            'static' => false,
                        ];
                    }
                }
            }
            if ($method->isPublic() && !self::internal($method)) {
                $entries[$name . '::' . $method->name->toString()] = self::callable('method', $method, $printer);
            }
        }

        return $entries;
    }

    /** @return array<string, mixed> */
    private static function callable(string $kind, Stmt\Function_|Stmt\ClassMethod $node, Standard $printer): array
    {
        $parameters = [];
        foreach ($node->params as $parameter) {
            $parameters[] = [
                'name' => $parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name) ? $parameter->var->name : '?',
                'type' => self::type($parameter->type),
                'default' => $parameter->default === null ? null : $printer->prettyPrintExpr($parameter->default),
                'variadic' => $parameter->variadic,
                'byRef' => $parameter->byRef,
            ];
        }

        return [
            'kind' => $kind,
            'static' => $node instanceof Stmt\ClassMethod && $node->isStatic(),
            'params' => $parameters,
            'return' => self::type($node->returnType),
        ];
    }

    /**
     * A type as the sorted list of its parts: "?string" is ["null", "string"]. No type at all is ["(none)"].
     *
     * @return list<string>
     */
    private static function type(?Node $type): array
    {
        if ($type === null) {
            return ['(none)'];
        }
        if ($type instanceof Node\NullableType) {
            $parts = [...self::type($type->type), 'null'];
        } elseif ($type instanceof Node\UnionType) {
            $parts = array_merge(...array_map(self::type(...), $type->types));
        } elseif ($type instanceof Node\IntersectionType) {
            $inner = array_map(static fn (Node $part): string => self::type($part)[0], $type->types);
            sort($inner, SORT_STRING);
            $parts = [implode('&', $inner)];
        } elseif ($type instanceof Node\Name) {
            $parts = [$type->isSpecialClassName() ? $type->toLowerString() : '\\' . $type->toString()];
        } else {
            $parts = [strtolower((string) $type)];
        }
        $parts = array_values(array_unique($parts));
        sort($parts, SORT_STRING);

        return $parts;
    }

    private static function internal(Node $node): bool
    {
        $comment = $node->getDocComment();

        return $comment !== null && preg_match('/@internal\b/', $comment->getText()) === 1;
    }

    private static function short(string $name, string $prefix): string
    {
        return str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : '\\' . $name;
    }
}
