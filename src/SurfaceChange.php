<?php

declare(strict_types=1);

namespace Runio\Review;

/**
 * What a change does to the public names of a library: what it breaks for the people who call them, and what
 * it adds.
 *
 * A name that was added is written the way the roadmap writes it: "slider(label, default)" for a new function
 * with its arguments in their order, "table(+rowButtons)" for a new argument at the end of one that exists.
 */
final class SurfaceChange
{
    /**
     * @param list<string> $breaks
     * @param list<string> $added
     */
    private function __construct(private readonly array $breaks, private readonly array $added)
    {
    }

    public static function between(Surface $base, Surface $head): self
    {
        $before = $base->entries();
        $after = $head->entries();
        $breaks = [];
        $added = [];

        foreach ($before as $key => $old) {
            $label = self::label($key, $old);
            if (!isset($after[$key])) {
                $breaks[] = '`' . $label . '` is gone';
                continue;
            }
            $new = $after[$key];
            if ($old['kind'] !== $new['kind']) {
                $breaks[] = '`' . $label . '` was a ' . $old['kind'] . ' and is a ' . $new['kind'];
            } elseif (isset($old['params'])) {
                self::signature($key, $label, $old, $new, $breaks, $added);
            } elseif ($old != $new) {
                $breaks[] = '`' . $label . '` changed';
            }
        }
        foreach ($after as $key => $new) {
            if (!isset($before[$key])) {
                $added[] = isset($new['params']) ? $key . '(' . implode(', ', array_column($new['params'], 'name')) . ')' : $key;
            }
        }
        sort($breaks, SORT_STRING);
        sort($added, SORT_STRING);

        return new self($breaks, $added);
    }

    /** @return list<string> one sentence for each change that breaks code which calls the library */
    public function breaks(): array
    {
        return $this->breaks;
    }

    /** @return list<string> the names that were added, sorted */
    public function added(): array
    {
        return $this->added;
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @param list<string>         $breaks
     * @param list<string>         $added
     */
    private static function signature(string $key, string $label, array $old, array $new, array &$breaks, array &$added): void
    {
        $names = array_column($old['params'], 'name');
        $now = array_column($new['params'], 'name');
        if (array_slice($now, 0, count($names)) !== $names) {
            $breaks[] = 'the arguments of `' . $label . '` changed: (' . implode(', ', $names) . ') became (' . implode(', ', $now) . ')';

            return;
        }

        foreach ($old['params'] as $index => $was) {
            $is = $new['params'][$index];
            if ($was['type'] !== $is['type'] && !self::takesMore($was['type'], $is['type'])) {
                $breaks[] = '`' . $was['name'] . '` of `' . $label . '` took `' . implode('|', $was['type']) . '` and takes `' . implode('|', $is['type']) . '`';
            }
            // An argument that gets a default where it had none breaks nobody. Every other change of a default does.
            if ($was['default'] !== $is['default'] && $was['default'] !== null) {
                $breaks[] = 'the default of `' . $was['name'] . '` of `' . $label . '` changed';
            }
            if ($was['variadic'] !== $is['variadic'] || $was['byRef'] !== $is['byRef']) {
                $breaks[] = '`' . $was['name'] . '` of `' . $label . '` changed how it is passed';
            }
        }
        foreach (array_slice($new['params'], count($names)) as $extra) {
            if ($extra['default'] === null && !$extra['variadic']) {
                $breaks[] = '`' . $label . '` got the argument `' . $extra['name'] . '` without a default';
            } else {
                $added[] = $key . '(+' . $extra['name'] . ')';
            }
        }
        if ($old['return'] !== $new['return']) {
            $breaks[] = '`' . $label . '` returned `' . implode('|', $old['return']) . '` and returns `' . implode('|', $new['return']) . '`';
        }
        if ($old['static'] !== $new['static']) {
            $breaks[] = '`' . $label . '` changed between static and not static';
        }
    }

    /**
     * Whether an argument still takes everything it took before.
     *
     * @param list<string> $was
     * @param list<string> $is
     */
    private static function takesMore(array $was, array $is): bool
    {
        return $is === ['mixed'] || $is === ['(none)'] || array_diff($was, $is) === [];
    }

    /** @param array<string, mixed> $entry */
    private static function label(string $key, array $entry): string
    {
        return isset($entry['params']) ? $key . '()' : $key;
    }
}
