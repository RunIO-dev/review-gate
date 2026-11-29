<?php

declare(strict_types=1);

namespace Runio\Review;

/**
 * What the risk script found for one pull request.
 *
 * Green: what the rules call green, such as documents. Amber: code that keeps the public names, or brings
 * exactly the names of its item of the roadmap. Red: everything that waits for the maintainer.
 */
final class Report
{
    /**
     * @param 'green'|'amber'|'red'                                                 $class
     * @param list<array{class: string, rule: string, path: ?string, what: string}> $reasons why it is not green
     * @param array<string, string>                                                 $files   each changed path and its class
     * @param ?string                                                               $item    the item of the roadmap that the pull request takes
     * @param list<string>                                                          $names   the public names that it adds
     * @param list<string>                                                          $notes   what a reviewer should look at
     */
    public function __construct(
        public readonly string $class,
        public readonly array $reasons,
        public readonly array $files,
        public readonly ?string $item,
        public readonly array $names,
        public readonly array $notes,
        public readonly string $base,
        public readonly string $head,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'class' => $this->class,
            'item' => $this->item,
            'names' => $this->names,
            'reasons' => $this->reasons,
            'notes' => $this->notes,
            'files' => $this->files,
            'base' => $this->base,
            'head' => $this->head,
        ];
    }

    public function text(): string
    {
        $counts = array_count_values($this->files) + ['red' => 0, 'amber' => 0, 'green' => 0];
        $lines = [
            'risk: ' . $this->class,
            'item: ' . ($this->item ?? 'none'),
            'names: ' . ($this->names === [] ? 'none' : implode(', ', $this->names)),
            sprintf('files: %d (%d red, %d amber, %d green)', count($this->files), $counts['red'], $counts['amber'], $counts['green']),
            'commits: ' . substr($this->base, 0, 7) . ' to ' . substr($this->head, 0, 7),
        ];
        foreach (['red', 'amber'] as $class) {
            $mine = array_filter($this->reasons, static fn (array $reason): bool => $reason['class'] === $class);
            if ($mine === []) {
                continue;
            }
            $lines[] = '';
            $lines[] = $class;
            foreach ($mine as $reason) {
                $lines[] = '  ' . ($reason['path'] ?? $reason['rule']) . ': ' . $reason['what'];
            }
        }
        if ($this->notes !== []) {
            $lines[] = '';
            $lines[] = 'notes';
            foreach ($this->notes as $note) {
                $lines[] = '  ' . $note;
            }
        }

        return implode("\n", $lines) . "\n";
    }
}
