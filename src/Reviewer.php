<?php

declare(strict_types=1);

namespace Runio\Review;

/**
 * Asks one reviewer: a fresh session of a model that knows nothing of the session that wrote the code.
 *
 * The session gets three tools, to read, to list and to search files, and all three are held inside the
 * folder of the material. It can run nothing, write nothing and reach no network. It gets none of the
 * settings, memory, skills or plugins of the person who starts it. Its answer has a fixed form.
 *
 * Whatever is not a clear "approve" counts as no: no answer, an answer in another form, a session that ran
 * out of time or money, an approval that names a blocker.
 */
final class Reviewer
{
    /** The form of the answer. */
    public const SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['verdict', 'summary', 'checked', 'findings'],
        'properties' => [
            'verdict' => ['enum' => ['approve', 'request_changes', 'unsure']],
            'summary' => ['type' => 'string', 'description' => 'Two or three sentences: what the change does and why this verdict.'],
            'checked' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'One line for each part of the change that was read and checked against the code around it.'],
            'findings' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['file', 'severity', 'what', 'scenario'],
                    'properties' => [
                        'file' => ['type' => 'string', 'description' => 'Path inside after/, without "after/".'],
                        'line' => ['type' => 'integer'],
                        'severity' => ['enum' => ['blocker', 'concern', 'note']],
                        'what' => ['type' => 'string', 'description' => 'What is wrong, in one or two sentences.'],
                        'scenario' => ['type' => 'string', 'description' => 'The input or the steps that show it, and what happens then.'],
                    ],
                ],
            ],
        ],
    ];

    /** @param list<string> $command the program that runs a model, with the arguments that come first */
    public function __construct(private readonly array $command = ['claude'])
    {
    }

    /**
     * @param array{name: string, brief: string, model: string, effort?: string, budget?: float, seconds?: int} $reviewer
     * @param ?string                                                                                           $riskReport the report of the risk script, or null to ask without it
     */
    public function review(array $reviewer, Material $material, ?string $riskReport): Verdict
    {
        $seconds = (int) ($reviewer['seconds'] ?? 1200);
        $arguments = [
            ...$this->command,
            '-p',
            '--model', $reviewer['model'],
            '--restricted', '--safe-mode', '--strict-mcp-config',
            '--tools', 'Read,Glob,Grep',
            '--permission-mode', 'acceptEdits', '--permission-prompts', 'none',
            '--no-session-persistence',
            '--max-budget-usd', (string) ($reviewer['budget'] ?? 4.0),
            '--output-format', 'stream-json', '--verbose',
            '--json-schema', json_encode(self::SCHEMA, JSON_THROW_ON_ERROR),
            '--append-system-prompt', $reviewer['brief'],
        ];
        if (isset($reviewer['effort'])) {
            array_push($arguments, '--effort', $reviewer['effort']);
        }

        // The question goes in through a file: it is too long for an argument, and a pipe could fill up.
        $question = tempnam(sys_get_temp_dir(), 'review-question-');
        file_put_contents($question, $material->prompt($riskReport));
        $started = microtime(true);
        try {
            [$output, $problem] = $this->run($arguments, $question, $material->folder, $seconds);
        } finally {
            unlink($question);
        }
        $result = self::result($output);
        $problem ??= self::problemOf($result);
        $answer = $problem === null ? $result['structured_output'] : [];

        $verdict = $problem === null ? $answer['verdict'] : 'unsure';
        foreach ($answer['findings'] ?? [] as $finding) {
            if ($verdict === 'approve' && $finding['severity'] === 'blocker') {
                $verdict = 'request_changes';
            }
        }

        return new Verdict(
            $reviewer['name'],
            $reviewer['model'],
            $verdict,
            (string) ($answer['summary'] ?? ''),
            $answer['findings'] ?? [],
            $answer['checked'] ?? [],
            isset($result['total_cost_usd']) ? (float) $result['total_cost_usd'] : null,
            microtime(true) - $started,
            $problem,
        );
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{string, ?string} what the program printed, and why it gave no answer when it gave none
     */
    private function run(array $arguments, string $question, string $folder, int $seconds): array
    {
        // Nothing of the person's shell reaches the session, only what the program needs to log in.
        $environment = ['LANG' => 'C.UTF-8'];
        foreach (['HOME', 'PATH', 'USER', 'XDG_RUNTIME_DIR', 'ANTHROPIC_API_KEY', 'CLAUDE_CODE_OAUTH_TOKEN'] as $name) {
            if (getenv($name) !== false) {
                $environment[$name] = (string) getenv($name);
            }
        }

        $process = proc_open($arguments, [0 => ['file', $question, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $folder, $environment);
        if (!is_resource($process)) {
            return ['', 'the program could not be started'];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $errors = '';
        $deadline = microtime(true) + $seconds;
        while (!feof($pipes[1]) || !feof($pipes[2])) {
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                proc_close($process);

                return [$output, 'the reviewer took longer than ' . $seconds . ' seconds and was stopped'];
            }
            $read = array_filter([$pipes[1], $pipes[2]], static fn ($pipe): bool => !feof($pipe));
            $write = $except = null;
            if ($read !== [] && stream_select($read, $write, $except, 1) > 0) {
                $output .= (string) stream_get_contents($pipes[1]);
                $errors .= (string) stream_get_contents($pipes[2]);
            }
        }
        $status = proc_close($process);

        return [$output, $status === 0 ? null : 'the program ended with ' . $status . ': ' . substr(trim($errors), 0, 300)];
    }

    /**
     * The last line that holds a result.
     *
     * @return array<string, mixed>
     */
    private static function result(string $output): array
    {
        $result = [];
        foreach (explode("\n", $output) as $line) {
            $event = json_decode($line, true);
            if (is_array($event) && ($event['type'] ?? null) === 'result') {
                $result = $event;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $result */
    private static function problemOf(array $result): ?string
    {
        if ($result === []) {
            return 'the program gave no result';
        }
        if (($result['is_error'] ?? false) === true) {
            return 'the session ended with an error: ' . ($result['subtype'] ?? 'unknown');
        }
        $answer = $result['structured_output'] ?? null;
        if (!is_array($answer) || !in_array($answer['verdict'] ?? null, ['approve', 'request_changes', 'unsure'], true)) {
            return 'the answer has no verdict in the fixed form';
        }
        if (!is_array($answer['findings'] ?? null) || !array_is_list($answer['findings'])) {
            return 'the findings of the answer are no list';
        }
        foreach ($answer['findings'] as $finding) {
            $complete = is_array($finding) && is_string($finding['file'] ?? null) && is_string($finding['what'] ?? null);
            if (!$complete || !in_array($finding['severity'] ?? null, ['blocker', 'concern', 'note'], true)) {
                return 'a finding of the answer is not in the fixed form';
            }
        }

        return null;
    }
}
