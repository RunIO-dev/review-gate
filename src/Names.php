<?php

declare(strict_types=1);

namespace Runio\Review;

/**
 * Reads the names that an item of the roadmap may bring. They stand after "Names:" at the end of the item.
 *
 *     none.
 *     `slider(label, default)`, `table(+rowButtons)`, `Testing\ToolTester`, `Testing\ToolTester::open(file, user)`.
 *
 * `f(a, b)` is a new function with its arguments in their order. `f(+x)` is a new argument at the end of a
 * function that exists. A name without brackets is a class, `Class::$x` a property and `Class::X` a constant.
 */
final class Names
{
    private const NAME = '[A-Za-z_][A-Za-z0-9_]*';

    /**
     * @return list<string>|null the names, sorted, each new argument as a name of its own. Null when the line
     *                           cannot be read: such a line approves nothing.
     */
    public static function read(string $line): ?array
    {
        $line = trim($line);
        if (preg_match('/^none\.?$/i', $line) === 1) {
            return [];
        }
        // Entries in backticks with commas between them and maybe a full stop at the end. No other word.
        if (preg_match('/^`[^`]*`(?:\s*,\s*`[^`]*`)*\s*\.?$/', $line) !== 1) {
            return null;
        }
        preg_match_all('/`([^`]*)`/', $line, $found);

        $names = [];
        foreach ($found[1] as $entry) {
            $read = self::entry(trim($entry));
            if ($read === null) {
                return null;
            }
            array_push($names, ...$read);
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);

        return $names;
    }

    /** @return list<string>|null */
    private static function entry(string $entry): ?array
    {
        $path = '(?:' . self::NAME . '\\\\)*' . self::NAME;

        if (preg_match('/^' . $path . '(?:::\$?' . self::NAME . ')?$/', $entry) === 1) {
            return [$entry];
        }
        if (preg_match('/^((?:' . $path . '::)?' . $path . ')\(([^()]*)\)$/', $entry, $match) !== 1) {
            return null;
        }

        $arguments = array_map(trim(...), explode(',', $match[2]));
        if ($arguments === ['']) {
            return [$match[1] . '()'];
        }
        $new = array_filter($arguments, static fn (string $argument): bool => str_starts_with($argument, '+'));
        if ($new !== [] && count($new) !== count($arguments)) {
            return null;
        }
        $plain = array_map(static fn (string $argument): string => ltrim($argument, '+'), $arguments);
        foreach ($plain as $argument) {
            if (preg_match('/^' . self::NAME . '$/', $argument) !== 1) {
                return null;
            }
        }
        if (count(array_unique($plain)) !== count($plain)) {
            return null;
        }

        return $new === []
            ? [$match[1] . '(' . implode(', ', $plain) . ')']
            : array_map(static fn (string $argument): string => $match[1] . '(+' . $argument . ')', $plain);
    }
}
