<?php

declare(strict_types=1);

namespace Runio\Review;

/**
 * The roadmap as the risk script needs it: the items under "Ready" in their order, the items under
 * "In review", and everything else as one text.
 *
 * A pull request may do two things to the roadmap. It may move the first item under "Ready" to "In review",
 * with words added at its end, such as the link to the pull request. And it may take an item off "In review".
 * Every other change is the maintainer's.
 */
final class Roadmap
{
    /**
     * @param array<string, string> $ready    the number of an item, such as "R7", and its text
     * @param array<string, string> $inReview
     * @param string                $rest     the roadmap without these items
     */
    private function __construct(
        private readonly array $ready,
        private readonly array $inReview,
        private readonly string $rest,
    ) {
    }

    public static function read(string $markdown): self
    {
        $section = '';
        $ready = [];
        $inReview = [];
        $rest = [];

        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (preg_match('/^##\s+(.*?)\s*$/', $line, $match) === 1) {
                $section = strtolower($match[1]);
            } elseif ($section === 'ready' && preg_match('/^\d+\.\s+(\*\*(R\d+):.*)$/', $line, $match) === 1) {
                $ready[$match[2]] = rtrim($match[1]);
                continue;
            } elseif ($section === 'in review') {
                if (preg_match('/^-\s+(\*\*(R\d+):.*)$/', $line, $match) === 1) {
                    $inReview[$match[2]] = rtrim($match[1]);
                    continue;
                }
                // What stands there while the list is empty, and the empty lines around the list.
                if (in_array(trim($line), ['', 'Nothing yet.'], true)) {
                    continue;
                }
            }
            $rest[] = $line;
        }

        return new self($ready, $inReview, implode("\n", $rest));
    }

    /** @return list<string> the numbers of the items under "Ready", in the order of the work */
    public function ready(): array
    {
        return array_keys($this->ready);
    }

    /** @return list<string> */
    public function inReview(): array
    {
        return array_keys($this->inReview);
    }

    /**
     * The names that an item may bring.
     *
     * @return list<string>|null null when the item is not there, has no line of names, or the line cannot be read
     */
    public function names(string $item): ?array
    {
        $text = $this->ready[$item] ?? $this->inReview[$item] ?? null;
        $list = 'none\.?|`[^`]*`(?:\s*,\s*`[^`]*`)*\s*\.?';
        // After the names only words without a name may follow: the link to the pull request of the item.
        if ($text === null || preg_match('/^.*\bNames:\s*(' . $list . ')([^`]*)$/is', $text, $match) !== 1) {
            return null;
        }

        return Names::read($match[1]);
    }

    /** What the roadmap of a pull request did to this one. */
    public function movedBy(self $head): RoadmapMove
    {
        $problems = [];
        if ($this->rest !== $head->rest) {
            $problems[] = 'the roadmap changed outside the items that a pull request may move';
        }

        $item = null;
        $before = array_keys($this->ready);
        $after = array_keys($head->ready);
        if ($before !== [] && $after === array_slice($before, 1)) {
            $item = $before[0];
        } elseif ($after !== $before) {
            $problems[] = 'the items under "Ready" changed: only the first one may move, and only to "In review"';
        }
        foreach ($head->ready as $id => $text) {
            if (isset($this->ready[$id]) && $this->ready[$id] !== $text) {
                $problems[] = 'the text of ' . $id . ' changed';
            }
        }

        foreach ($head->inReview as $id => $text) {
            if ($id === $item) {
                if (!str_starts_with($text, $this->ready[$id])) {
                    $problems[] = 'the text of ' . $id . ' changed';
                }
            } elseif (!isset($this->inReview[$id])) {
                $problems[] = $id . ' is new under "In review"';
            } elseif ($this->inReview[$id] !== $text) {
                $problems[] = 'the text of ' . $id . ' changed';
            }
        }
        if ($item !== null && !isset($head->inReview[$item])) {
            $problems[] = $item . ' left "Ready" and did not arrive under "In review"';
        }

        $takenOff = array_values(array_diff(array_keys($this->inReview), array_keys($head->inReview)));

        return new RoadmapMove($problems === [] ? $item : null, $problems, $takenOff);
    }
}
