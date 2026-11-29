<?php

declare(strict_types=1);

namespace Runio\Review;

/**
 * Reads a git repository without checking anything out and without running anything of it.
 *
 * Every file comes out of git's store as text. A path of a pull request is never part of a shell command:
 * git is started with a list of arguments. Programs that git could start for a diff are switched off.
 */
final class Repository
{
    public function __construct(private readonly string $directory)
    {
    }

    /** The full hash of a commit, from a branch, a tag or a hash. */
    public function commit(string $name): string
    {
        $hash = trim($this->git(['rev-parse', '--verify', '--quiet', '--end-of-options', $name . '^{commit}'], true) ?? '');
        if (preg_match('/^[0-9a-f]{40,64}$/', $hash) !== 1) {
            throw new Unreadable('no commit with the name ' . $name);
        }

        return $hash;
    }

    public function mergeBase(string $one, string $other): ?string
    {
        $hash = trim($this->git(['merge-base', $one, $other], true) ?? '');

        return $hash === '' ? null : $hash;
    }

    /** @return list<Change> every file that differs between two commits. A file that moved is one deleted and one added. */
    public function changes(string $base, string $head): array
    {
        $lines = [];
        foreach ($this->records(['diff', '--numstat', '-z', '--no-renames', '--no-ext-diff', '--no-textconv', $base, $head]) as $record) {
            [$added, $deleted, $path] = explode("\t", $record, 3) + [null, null, null];
            if ($path !== null) {
                $lines[$path] = $added === '-' ? null : [(int) $added, (int) $deleted];
            }
        }

        $changes = [];
        $records = $this->records(['diff', '--raw', '-z', '--no-renames', '--no-abbrev', '--no-ext-diff', '--no-textconv', $base, $head]);
        for ($at = 0; $at + 1 < count($records); $at += 2) {
            if (preg_match('/^:(\d{6}) (\d{6}) [0-9a-f]+ [0-9a-f]+ ([A-Z])/', $records[$at], $match) !== 1) {
                throw new Unreadable('git lists a change that cannot be read');
            }
            $path = $records[$at + 1];
            $changes[] = new Change($path, $match[3], $match[1], $match[2], $lines[$path][0] ?? null, $lines[$path][1] ?? null);
        }

        return $changes;
    }

    /** The content of a file at a commit. Null when it is not there. */
    public function read(string $commit, string $path): ?string
    {
        return $this->git(['cat-file', 'blob', $commit . ':' . $path], true);
    }

    /** @return list<string> the path of every file at a commit */
    public function files(string $commit): array
    {
        return $this->records(['ls-tree', '-r', '-z', '--name-only', $commit]);
    }

    /** @return list<string> the lines that a change adds to one file */
    public function addedLines(string $base, string $head, string $path): array
    {
        $diff = $this->git(['diff', '--unified=0', '--no-color', '--no-renames', '--no-ext-diff', '--no-textconv', $base, $head, '--', $path]);
        $lines = [];
        $inside = false;
        foreach (explode("\n", $diff) as $line) {
            if (str_starts_with($line, '@@')) {
                $inside = true;
            } elseif ($inside && str_starts_with($line, '+')) {
                $lines[] = substr($line, 1);
            }
        }

        return $lines;
    }

    /** The change between two commits as one text, for a person or a model to read. */
    public function diff(string $base, string $head): string
    {
        return $this->git(['diff', '--no-color', '--no-renames', '--no-ext-diff', '--no-textconv', '--unified=10', $base, $head]);
    }

    /**
     * What the author wrote about each commit between two commits, oldest first.
     *
     * @param bool $withNumbers whether each message starts with the short number of its commit
     */
    public function messages(string $base, string $head, bool $withNumbers = true): string
    {
        return trim($this->git(['log', '--reverse', '--no-color', '--format=' . ($withNumbers ? '%h ' : '') . '%s%n%n%b', $base . '..' . $head]));
    }

    /**
     * Writes every file of a commit into a folder. The checkout of the person stays as it is, no hook runs,
     * and a link of the commit becomes a small text file that holds where the link points to.
     */
    public function export(string $commit, string $folder): void
    {
        if (!is_dir($folder) && !mkdir($folder, 0700, true)) {
            throw new Unreadable('the folder cannot be made: ' . $folder);
        }
        $index = $folder . '.index-' . bin2hex(random_bytes(6));
        try {
            $this->git(['read-tree', $commit], false, ['GIT_INDEX_FILE' => $index]);
            $this->git(
                ['-c', 'core.symlinks=false', 'checkout-index', '--all', '--force', '--prefix=' . rtrim($folder, '/') . '/'],
                false,
                ['GIT_INDEX_FILE' => $index],
            );
        } finally {
            if (is_file($index)) {
                unlink($index);
            }
        }
    }

    /** @return list<string> every site that the text files of a commit link to, in small letters */
    public function hosts(string $commit): array
    {
        $found = $this->git(['grep', '-h', '-o', '-I', '-i', '-E', 'https?://[a-z0-9.-]+', $commit], true) ?? '';

        return self::hostsIn($found);
    }

    /** @return list<string> */
    public static function hostsIn(string $text): array
    {
        preg_match_all('#https?://([a-z0-9.-]+)#i', $text, $found);
        $hosts = [];
        foreach ($found[1] as $host) {
            $host = strtolower(trim($host, '.-'));
            if ($host !== '') {
                $hosts[$host] = true;
            }
        }

        return array_keys($hosts);
    }

    /** @param list<string> $arguments
     *  @return list<string> what git prints, cut at its zero bytes */
    private function records(array $arguments): array
    {
        $output = $this->git($arguments);

        return $output === '' ? [] : explode("\0", rtrim($output, "\0"));
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment more variables for git, next to the ones of this process
     *
     * @return ($mayFail is true ? ?string : string) what git prints. Null when git fails and that is allowed.
     */
    private function git(array $arguments, bool $mayFail = false, array $environment = []): ?string
    {
        $command = ['git', '-C', $this->directory, '-c', 'core.quotepath=off', '-c', 'core.pager=cat', '--no-optional-locks', ...$arguments];
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment === [] ? null : $environment + getenv(),
        );
        if (!is_resource($process)) {
            throw new Unreadable('git cannot be started');
        }
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $status = proc_close($process);

        if ($status !== 0) {
            if ($mayFail) {
                return null;
            }
            throw new Unreadable('git ' . $arguments[0] . ' failed: ' . trim((string) $errors));
        }

        return (string) $output;
    }
}
