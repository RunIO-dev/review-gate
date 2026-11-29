<?php

declare(strict_types=1);

namespace Runio\Review;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Counts what a file calls. The risk script compares the counts before and after a change: some calls may not
 * become more (exec, eval), and some may not become fewer (the escape of a text, the check of a token, the
 * assertions of a test).
 *
 * PHP is read as code, so a word in a comment or in a string is not a call. Other files are read as text.
 */
final class Counters
{
    /**
     * A function by its name in small letters ("hash_equals"), a static call as "Text::escape", a call on an
     * object as "->note", a new object as "new Reflection", and "eval", "backticks", "include",
     * "include of a path that is worked out", "(call by a variable)". "(assertions)" is every call whose name
     * starts with assert or expect.
     *
     * @return array<string, int>|null null when the file is not PHP that can be read
     */
    public static function ofPhp(string $source): ?array
    {
        try {
            $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
        } catch (Error) {
            return null;
        }

        $counts = [];
        foreach ((new NodeFinder())->find($statements, static fn (Node $node): bool => $node instanceof Expr) as $node) {
            foreach (self::names($node) as $name) {
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }
        ksort($counts, SORT_STRING);

        return $counts;
    }

    /**
     * @param array<string, string> $patterns a name and its regular expression
     *
     * @return array<string, int> how often each pattern is found. A pattern that is not found is left out.
     */
    public static function ofText(string $source, array $patterns): array
    {
        $counts = [];
        foreach ($patterns as $name => $pattern) {
            $found = preg_match_all($pattern, $source);
            if (is_int($found) && $found > 0) {
                $counts[$name] = $found;
            }
        }

        return $counts;
    }

    /** @return list<string> */
    private static function names(Node $node): array
    {
        if ($node instanceof Expr\FuncCall) {
            return [$node->name instanceof Node\Name ? strtolower($node->name->getLast()) : '(call by a variable)'];
        }
        if ($node instanceof Expr\StaticCall) {
            if (!$node->name instanceof Node\Identifier || !$node->class instanceof Node\Name) {
                return ['(call by a variable)'];
            }

            return self::withAssertion($node->class->getLast() . '::' . $node->name->toString(), $node->name->toString());
        }
        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            if (!$node->name instanceof Node\Identifier) {
                return ['(call by a variable)'];
            }

            return self::withAssertion('->' . $node->name->toString(), $node->name->toString());
        }
        if ($node instanceof Expr\New_) {
            return [$node->class instanceof Node\Name ? 'new ' . $node->class->getLast() : '(call by a variable)'];
        }

        if ($node instanceof Expr\Include_) {
            return self::isFixedPath($node->expr) ? ['include'] : ['include', 'include of a path that is worked out'];
        }

        return match (true) {
            $node instanceof Expr\Eval_ => ['eval'],
            $node instanceof Expr\ShellExec => ['backticks'],
            default => [],
        };
    }

    /** A path made of fixed text and of the folder of the file itself: __DIR__ . '/_shop.php'. */
    private static function isFixedPath(Expr $path): bool
    {
        if ($path instanceof Expr\BinaryOp\Concat) {
            return self::isFixedPath($path->left) && self::isFixedPath($path->right);
        }
        if ($path instanceof Expr\FuncCall) {
            return $path->name instanceof Node\Name
                && strtolower($path->name->getLast()) === 'dirname'
                && count($path->args) === 1
                && $path->args[0] instanceof Node\Arg
                && self::isFixedPath($path->args[0]->value);
        }

        return $path instanceof Node\Scalar\String_
            || $path instanceof Node\Scalar\MagicConst\Dir
            || $path instanceof Node\Scalar\MagicConst\File;
    }

    /** @return list<string> */
    private static function withAssertion(string $name, string $method): array
    {
        return preg_match('/^(assert|expect)/i', $method) === 1 ? [$name, '(assertions)'] : [$name];
    }
}
