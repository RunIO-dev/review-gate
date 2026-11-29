<?php

declare(strict_types=1);

namespace Runio\Review;

/** What one reviewer said about a pull request. */
final class Verdict
{
    /**
     * @param 'approve'|'request_changes'|'unsure'                                              $verdict  only "approve" lets a change through
     * @param list<array{file: string, line?: int, severity: string, what: string, scenario?: string}> $findings
     * @param list<string>                                                                      $checked  what the reviewer says it looked at
     * @param ?string                                                                           $problem  why there is no answer of the reviewer: then the verdict is "unsure"
     */
    public function __construct(
        public readonly string $name,
        public readonly string $model,
        public readonly string $verdict,
        public readonly string $summary,
        public readonly array $findings,
        public readonly array $checked,
        public readonly ?float $cost,
        public readonly float $seconds,
        public readonly ?string $problem,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public function text(): string
    {
        $blockers = count(array_filter($this->findings, static fn (array $finding): bool => $finding['severity'] === 'blocker'));
        $lines = [sprintf(
            '%s (%s): %s, %d findings, %d of them blockers, %s, %d s',
            $this->name,
            $this->model,
            $this->verdict,
            count($this->findings),
            $blockers,
            $this->cost === null ? 'cost not known' : '$' . number_format($this->cost, 2),
            (int) round($this->seconds),
        )];
        if ($this->problem !== null) {
            $lines[] = '  no answer: ' . $this->problem;
        }
        if ($this->summary !== '') {
            $lines[] = '  ' . $this->summary;
        }
        foreach ($this->findings as $finding) {
            $lines[] = '  ' . $finding['severity'] . '  ' . $finding['file'] . (isset($finding['line']) ? ':' . $finding['line'] : '') . '  ' . $finding['what'];
            if (($finding['scenario'] ?? '') !== '') {
                $lines[] = '      ' . $finding['scenario'];
            }
        }

        return implode("\n", $lines) . "\n";
    }
}
