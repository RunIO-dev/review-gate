<?php

declare(strict_types=1);

namespace Runio\Review;

use PhpParser\Error;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * The names of the tests in a file. A pull request may add tests. A test that was there and is gone, or has
 * another name, waits for the maintainer.
 */
final class TestNames
{
    /** @return list<string> the test methods of a PHPUnit file, sorted. None when the file cannot be read. */
    public static function ofPhp(string $source): array
    {
        try {
            $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
        } catch (Error) {
            return [];
        }

        $names = [];
        foreach ((new NodeFinder())->findInstanceOf($statements, ClassMethod::class) as $method) {
            if ($method->isPublic() && self::isTest($method)) {
                $names[] = $method->name->toString();
            }
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);

        return $names;
    }

    /** @return list<string> the titles of the tests in a script of Playwright or Vitest, sorted */
    public static function ofScript(string $source): array
    {
        preg_match_all('/^\s*(?:test|it)(?:\.(?:skip|only|fixme|fail|todo|concurrent))*\(\s*([\'"`])((?:\\\\.|(?!\1).)*)\1/m', $source, $found);
        $names = array_values(array_unique($found[2]));
        sort($names, SORT_STRING);

        return $names;
    }

    private static function isTest(ClassMethod $method): bool
    {
        if (str_starts_with($method->name->toString(), 'test')) {
            return true;
        }
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($attribute->name->getLast() === 'Test') {
                    return true;
                }
            }
        }
        $comment = $method->getDocComment();

        return $comment !== null && preg_match('/@test\b/', $comment->getText()) === 1;
    }
}
