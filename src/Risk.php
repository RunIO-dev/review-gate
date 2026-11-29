<?php

declare(strict_types=1);

namespace Runio\Review;

/**
 * Sorts a pull request by risk: green, amber or red. It follows fixed rules and reads text only: no model
 * decides here, and nothing of the pull request is run.
 *
 * Red is whatever waits for the maintainer: settings, safety code, a public name that the roadmap does not
 * approve, a test that is gone, a call that the library has no use for, a secret, anything unknown.
 * One red reason makes the whole pull request red.
 */
final class Risk
{
    /** Names that are kept free for examples and for the machine itself: no real site has one of them. */
    private const NO_REAL_SITE = '/^(?:localhost|127\.0\.0\.1|0\.0\.0\.0)$|(?:^|\.)example(?:\.(?:com|org|net))?$|\.(?:test|invalid|localhost)$/';

    /** @var list<array{class: string, rule: string, path: ?string, what: string}> */
    private array $reasons = [];

    /** @var list<string> */
    private array $notes = [];

    public function __construct(private readonly Repository $repository, private readonly Rules $rules)
    {
    }

    /**
     * @param string $base the branch that the pull request wants to get into
     * @param string $head the last commit of the pull request
     */
    public function assess(string $base, string $head): Report
    {
        $this->reasons = [];
        $this->notes = [];
        $from = $this->repository->commit($base);
        $to = $this->repository->commit($head);

        if ($this->repository->mergeBase($from, $to) !== $from) {
            $this->red('branch', null, 'the branch does not start at the tip of ' . $base . ': bring it up to date first');

            return new Report('red', $this->reasons, [], null, [], [], $from, $to);
        }

        $changes = $this->repository->changes($from, $to);
        $files = [];
        foreach ($changes as $change) {
            $files[$change->path] = $this->file($change);
        }

        $item = $this->roadmap($from, $to, $approved);
        $names = $this->names($changes, $from, $to, $item, $approved);
        foreach ($changes as $change) {
            $this->tests($change, $from, $to);
            $this->calls($change, $from, $to);
        }
        $this->newLines($changes, $from, $to);
        $this->size($changes);

        $class = 'green';
        foreach ($this->reasons as $reason) {
            if ($reason['class'] === 'red') {
                $class = 'red';
                break;
            }
            $class = 'amber';
        }

        return new Report($class, $this->reasons, $files, $item, $names, $this->notes, $from, $to);
    }

    /** The class of one file by its path and by its kind. */
    private function file(Change $change): string
    {
        [$class, $why] = $this->rules->classOf($change->path);
        if ($class !== 'green') {
            $this->reasons[] = ['class' => $class, 'rule' => 'path', 'path' => $change->path, 'what' => $why];
        }

        if ($change->newMode === '120000') {
            $class = $this->red('kind of file', $change->path, 'a link to another file');
        } elseif ($change->newMode === '160000') {
            $class = $this->red('kind of file', $change->path, 'another repository inside this one');
        } elseif ($change->newMode === '100755' && $change->oldMode !== '100755') {
            $class = $this->red('kind of file', $change->path, 'a file that may be run');
        }
        if (!$change->isText()) {
            $class = $this->red('kind of file', $change->path, 'not text: nobody can read it line by line');
        }

        return $class;
    }

    /**
     * The item of the roadmap that the pull request takes, if it takes one.
     *
     * @param list<string>|null $approved the names of that item. Null when its line cannot be read.
     */
    private function roadmap(string $from, string $to, ?array &$approved): ?string
    {
        $approved = [];
        $path = $this->rules->roadmap();
        if ($path === null) {
            return null;
        }
        $before = $this->repository->read($from, $path);
        $after = $this->repository->read($to, $path);
        if ($before === $after) {
            return null;
        }
        if ($before === null || $after === null) {
            $this->red('roadmap', $path, 'the roadmap was added or deleted');

            return null;
        }

        $roadmap = Roadmap::read($before);
        $move = $roadmap->movedBy(Roadmap::read($after));
        foreach ($move->problems as $problem) {
            $this->red('roadmap', $path, $problem);
        }
        foreach ($move->takenOff as $id) {
            $this->notes[] = $id . ' was taken off "In review": is its pull request merged, and does the changelog name it?';
        }
        if ($move->item !== null) {
            $approved = $roadmap->names($move->item);
            if ($approved === null) {
                $this->red('public names', $path, $move->item . ' has no line of names that can be read, so nobody approved its names');
            }
        }

        return $move->item;
    }

    /**
     * Compares the public names before and after with the names that the item approves.
     *
     * @param list<Change>      $changes
     * @param list<string>|null $approved
     *
     * @return list<string> the names that the pull request adds
     */
    private function names(array $changes, string $from, string $to, ?string $item, ?array $approved): array
    {
        $added = [];
        $touched = array_filter($changes, fn (Change $change): bool => Rules::anyMatches($this->rules->surface(), $change->path));
        if ($touched !== []) {
            try {
                $change = SurfaceChange::between($this->surface($from), $this->surface($to));
            } catch (Unreadable $unreadable) {
                $this->red('public names', null, $unreadable->getMessage());

                return [];
            }
            foreach ($change->breaks() as $break) {
                $this->red('public names', null, $break . ': that breaks code which uses the library');
            }
            $added = $change->added();
        }

        if ($item === null) {
            foreach ($added as $name) {
                $this->red('public names', null, '`' . $name . '` is new, and this pull request takes no item of the roadmap');
            }
        } elseif ($approved !== null) {
            foreach (array_diff($added, $approved) as $name) {
                $this->red('public names', null, '`' . $name . '` is not among the names of ' . $item);
            }
            foreach (array_diff($approved, $added) as $name) {
                $this->red('public names', null, '`' . $name . '` is among the names of ' . $item . ' and is missing');
            }
        }

        return $added;
    }

    private function surface(string $commit): Surface
    {
        $sources = [];
        foreach ($this->repository->files($commit) as $path) {
            if (Rules::anyMatches($this->rules->surface(), $path)) {
                $sources[$path] = (string) $this->repository->read($commit, $path);
            }
        }

        return Surface::of($sources, $this->rules->namespace());
    }

    /** A test that was there and is gone. */
    private function tests(Change $change, string $from, string $to): void
    {
        foreach (['php' => TestNames::ofPhp(...), 'script' => TestNames::ofScript(...)] as $kind => $read) {
            if (!Rules::anyMatches($this->rules->tests($kind), $change->path)) {
                continue;
            }
            $before = $read((string) $this->repository->read($from, $change->path));
            $after = $read((string) $this->repository->read($to, $change->path));
            foreach (array_diff($before, $after) as $name) {
                $this->red('tests', $change->path, 'the test `' . $name . '` is gone');
            }
        }
    }

    /** Calls that may not become more, and calls that may not become fewer. */
    private function calls(Change $change, string $from, string $to): void
    {
        if (!$change->isText()) {
            return;
        }
        $before = (string) $this->repository->read($from, $change->path);
        $after = (string) $this->repository->read($to, $change->path);

        foreach ($this->rules->php() as $rule) {
            if (!Rules::fits($rule[0], $change->path)) {
                continue;
            }
            $now = Counters::ofPhp($after);
            if ($now === null) {
                $this->red('calls', $change->path, $change->path . ' cannot be read as PHP');
                continue;
            }
            $this->compare($change->path, Counters::ofPhp($before) ?? [], $now, $rule['mayNotRise'] ?? [], $rule['mayNotFall'] ?? []);
        }
        foreach ($this->rules->text() as $rule) {
            if (!Rules::fits($rule[0], $change->path)) {
                continue;
            }
            $patterns = ($rule['mayNotRise'] ?? []) + ($rule['mayNotFall'] ?? []);
            $this->compare(
                $change->path,
                Counters::ofText($before, $patterns),
                Counters::ofText($after, $patterns),
                array_keys($rule['mayNotRise'] ?? []),
                array_keys($rule['mayNotFall'] ?? []),
            );
        }
    }

    /**
     * @param array<string, int> $before
     * @param array<string, int> $after
     * @param list<string>       $mayNotRise
     * @param list<string>       $mayNotFall
     */
    private function compare(string $path, array $before, array $after, array $mayNotRise, array $mayNotFall): void
    {
        foreach ($mayNotRise as $name) {
            if (($after[$name] ?? 0) > ($before[$name] ?? 0)) {
                $this->red('calls', $path, '`' . $name . '` went from ' . ($before[$name] ?? 0) . ' to ' . $after[$name] . ': more of it waits for the maintainer');
            }
        }
        foreach ($mayNotFall as $name) {
            if (($after[$name] ?? 0) < ($before[$name] ?? 0)) {
                $this->red('calls', $path, '`' . $name . '` went from ' . $before[$name] . ' to ' . ($after[$name] ?? 0) . ': less of it waits for the maintainer');
            }
        }
    }

    /**
     * What may not stand in a line that a pull request adds, and links to sites that the repository did not
     * link to before. A hit is named, and its text is not printed.
     *
     * The messages of the commits are as public as the lines: they are read for the same things. The name of
     * a file is read for the private words only, since a folder may well be called "media".
     *
     * @param list<Change> $changes
     */
    private function newLines(array $changes, string $from, string $to): void
    {
        $words = $this->rules->privateWords();
        $rules = $this->rules->addedLines();
        foreach ($words as $word) {
            $rules[] = ['**', $word, 'a private word'];
        }

        // A message belongs to no path: only a rule for every path says something about it.
        $messages = $this->repository->messages($from, $to, false);
        foreach ($rules as [$patterns, $expression, $what]) {
            if (in_array('**', (array) $patterns, true) && preg_match($expression, $messages) === 1) {
                $this->red('new lines', null, $what . ' in the message of a commit');
            }
        }

        $known = null;
        foreach ($changes as $change) {
            if ($change->status === 'D') {
                continue;
            }
            foreach ($words as $word) {
                if (preg_match($word, $change->path) === 1) {
                    $this->red('new lines', $change->path, 'a private word in the name of a file');
                }
            }
            if (!$change->isText()) {
                continue;
            }
            $lines = $this->repository->addedLines($from, $to, $change->path);
            $text = implode("\n", $lines);

            foreach ($rules as [$patterns, $expression, $what]) {
                if (Rules::fits($patterns, $change->path) && preg_match($expression, $text) === 1) {
                    $this->red('new lines', $change->path, $what . ' in a new line');
                }
            }
            if (Rules::fits($this->rules->newHosts(), $change->path) && ($hosts = Repository::hostsIn($text)) !== []) {
                $known ??= array_flip($this->repository->hosts($from));
                foreach ($hosts as $host) {
                    if (!isset($known[$host]) && preg_match(self::NO_REAL_SITE, $host) !== 1) {
                        $this->red('links', $change->path, 'a link to ' . $host . ', a site that the repository did not link to before');
                    }
                }
            }
        }
    }

    /** @param list<Change> $changes */
    private function size(array $changes): void
    {
        $largest = $this->rules->largest();
        if ($largest === null) {
            return;
        }
        $lines = 0;
        foreach ($changes as $change) {
            if (Rules::fits($largest['paths'], $change->path)) {
                $lines += $change->added ?? 0;
            }
        }
        if ($lines > $largest['lines']) {
            $this->red('size', null, $lines . ' new lines, more than ' . $largest['lines'] . ': too many to review well in one piece');
        }
    }

    private function red(string $rule, ?string $path, string $what): string
    {
        $reason = ['class' => 'red', 'rule' => $rule, 'path' => $path, 'what' => $what];
        if (!in_array($reason, $this->reasons, true)) {
            $this->reasons[] = $reason;
        }

        return 'red';
    }
}
