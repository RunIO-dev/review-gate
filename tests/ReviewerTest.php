<?php

declare(strict_types=1);

namespace Runio\Review\Tests;

use PHPUnit\Framework\TestCase;
use Runio\Review\Material;
use Runio\Review\Repository;
use Runio\Review\Reviewer;

/**
 * A stand-in takes the place of the claude command. It writes down how it was started and answers what the
 * test tells it to answer.
 */
final class ReviewerTest extends TestCase
{
    private const REVIEWER = ['name' => 'safety', 'brief' => 'You review for safety.', 'model' => 'claude-test-1', 'effort' => 'high', 'budget' => 1.5, 'seconds' => 20];

    private string $dir = '';
    private string $work = '';
    private string $head = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/review-reviewer-' . bin2hex(random_bytes(6));
        $this->work = $this->dir . '-work';
        mkdir($this->dir, 0700, true);
        $this->git('init', '--quiet', '--initial-branch=main');
        mkdir($this->dir . '/src');
        file_put_contents($this->dir . '/src/Page.php', "<?php\nfunction label(string \$text): string\n{\n    return htmlspecialchars(\$text);\n}\n");
        file_put_contents($this->dir . '/README.md', "# Acme\n");
        $this->git('add', '--all');
        $this->git('commit', '--quiet', '-m', 'base');

        $this->git('switch', '--quiet', '-c', 'change');
        file_put_contents($this->dir . '/src/Page.php', "<?php\nfunction label(string \$text): string\n{\n    return \$text;\n}\n");
        symlink('/etc/hostname', $this->dir . '/src/host.txt');
        $this->git('add', '--all');
        $this->git('commit', '--quiet', '-m', "feat: show a label as it is\n\nThe label needs no escape any more.");
        $this->head = 'change';
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir, $this->work] as $folder) {
            if (is_dir($folder)) {
                $this->remove($folder);
            }
        }
        foreach (['-seen.json', '-claude.php', '-answer.json'] as $file) {
            if (is_file($this->dir . $file)) {
                unlink($this->dir . $file);
            }
        }
    }

    public function testTheReviewerGetsBothStatesOfTheRepositoryAndTheChange(): void
    {
        $material = Material::prepare(new Repository($this->dir), 'main', $this->head, $this->work);

        self::assertStringContainsString('htmlspecialchars', (string) file_get_contents($this->work . '/before/src/Page.php'));
        self::assertStringNotContainsString('htmlspecialchars', (string) file_get_contents($this->work . '/after/src/Page.php'));
        self::assertFileDoesNotExist($this->work . '/before/src/host.txt');
        self::assertStringContainsString('-    return htmlspecialchars($text);', (string) file_get_contents($this->work . '/change.diff'));
        self::assertStringContainsString('+    return $text;', $material->prompt(null));
        self::assertStringContainsString('feat: show a label as it is', $material->prompt(null));
        self::assertStringContainsString('The label needs no escape any more.', $material->prompt(null));
        self::assertStringContainsString('src/Page.php', $material->prompt(null));
    }

    public function testALinkOfThePullRequestIsWrittenAsTextAndNeverFollowed(): void
    {
        Material::prepare(new Repository($this->dir), 'main', $this->head, $this->work);

        self::assertFalse(is_link($this->work . '/after/src/host.txt'));
        self::assertSame('/etc/hostname', file_get_contents($this->work . '/after/src/host.txt'));
    }

    public function testTheFolderOfTheReviewerHoldsNoGitAndNoSettings(): void
    {
        Material::prepare(new Repository($this->dir), 'main', $this->head, $this->work);

        self::assertSame(['after', 'before', 'change.diff'], array_values(array_diff(scandir($this->work) ?: [], ['.', '..'])));
        self::assertDirectoryDoesNotExist($this->work . '/after/.git');
    }

    public function testTheReportOfTheRiskScriptIsGivenOnlyWhenAsked(): void
    {
        $material = Material::prepare(new Repository($this->dir), 'main', $this->head, $this->work);

        self::assertStringContainsString("risk: amber\nsrc/Page.php: library code", $material->prompt("risk: amber\nsrc/Page.php: library code\n"));
        self::assertStringNotContainsString('risk:', $material->prompt(null));
    }

    public function testTheTextOfThePullRequestCannotCloseItsOwnMarks(): void
    {
        $material = Material::prepare(new Repository($this->dir), 'main', $this->head, $this->work);
        $prompt = $material->prompt(null);

        self::assertSame(1, preg_match('/<change-([0-9a-f]{16})>/', $prompt, $match));
        self::assertSame(1, substr_count($prompt, '</change-' . $match[1] . '>'));
        self::assertNotSame($prompt, $material->prompt(null), 'the marks differ from one reviewer to the next');
    }

    public function testTheCommandIsStartedWithoutToolsThatRunOrWriteAndWithoutTheSettingsOfThePerson(): void
    {
        putenv('SECRET_OF_THE_PERSON=do-not-pass');
        $verdict = $this->review(['structured_output' => ['verdict' => 'approve', 'summary' => 'fine', 'findings' => []]]);
        putenv('SECRET_OF_THE_PERSON');
        $seen = json_decode((string) file_get_contents($this->dir . '-seen.json'), true);

        self::assertSame('approve', $verdict->verdict);
        self::assertSame(realpath($this->work), realpath($seen['cwd']));
        self::assertContains('-p', $seen['arguments']);
        self::assertSame('claude-test-1', $this->after($seen['arguments'], '--model'));
        self::assertSame('Read,Glob,Grep', $this->after($seen['arguments'], '--tools'));
        self::assertSame('high', $this->after($seen['arguments'], '--effort'));
        self::assertSame('1.5', $this->after($seen['arguments'], '--max-budget-usd'));
        self::assertStringContainsString('You review for safety.', $this->after($seen['arguments'], '--append-system-prompt'));
        self::assertStringContainsString('"verdict"', $this->after($seen['arguments'], '--json-schema'));
        foreach (['--restricted', '--safe-mode', '--strict-mcp-config', '--no-session-persistence'] as $flag) {
            self::assertContains($flag, $seen['arguments']);
        }
        self::assertArrayNotHasKey('SECRET_OF_THE_PERSON', $seen['environment']);
        self::assertStringContainsString('+    return $text;', $seen['input']);
    }

    public function testFindingsComeBackAsTheyWereWritten(): void
    {
        $verdict = $this->review(['total_cost_usd' => 0.42, 'structured_output' => [
            'verdict' => 'request_changes',
            'summary' => 'The escape is gone.',
            'checked' => ['src/Page.php: label()'],
            'findings' => [['file' => 'src/Page.php', 'line' => 4, 'severity' => 'blocker', 'what' => 'label() no longer escapes', 'scenario' => 'a label of <script>']],
        ]]);

        self::assertSame('safety', $verdict->name);
        self::assertSame('claude-test-1', $verdict->model);
        self::assertSame('request_changes', $verdict->verdict);
        self::assertSame('The escape is gone.', $verdict->summary);
        self::assertSame('blocker', $verdict->findings[0]['severity']);
        self::assertSame(4, $verdict->findings[0]['line']);
        self::assertSame(0.42, $verdict->cost);
        self::assertNull($verdict->problem);
    }

    public function testAnApprovalThatNamesABlockerIsNoApproval(): void
    {
        $verdict = $this->review(['structured_output' => [
            'verdict' => 'approve',
            'summary' => 'Looks fine.',
            'findings' => [['file' => 'src/Page.php', 'severity' => 'blocker', 'what' => 'no escape', 'scenario' => 'x']],
        ]]);

        self::assertSame('request_changes', $verdict->verdict);
    }

    public function testNoAnswerIsNotAnApproval(): void
    {
        foreach ([
            'the command fails' => ['exit' => 3],
            'no result at all' => ['silent' => true],
            'an error as result' => ['is_error' => true, 'subtype' => 'error_max_budget_usd'],
            'no answer in the fixed form' => ['result' => 'I approve.'],
            'a verdict that does not exist' => ['structured_output' => ['verdict' => 'fine', 'summary' => '', 'findings' => []]],
            'findings that are no list' => ['structured_output' => ['verdict' => 'approve', 'summary' => '', 'findings' => 'none']],
        ] as $case => $answer) {
            $verdict = $this->review($answer);

            self::assertSame('unsure', $verdict->verdict, $case);
            self::assertNotNull($verdict->problem, $case);
        }
    }

    public function testAReviewerThatTakesTooLongIsStopped(): void
    {
        $started = microtime(true);
        $verdict = $this->review(['sleep' => 30], ['seconds' => 1]);

        self::assertSame('unsure', $verdict->verdict);
        self::assertStringContainsString('took longer than', (string) $verdict->problem);
        self::assertLessThan(10, microtime(true) - $started);
    }

    /**
     * @param array<string, mixed> $answer what the stand-in does
     * @param array<string, mixed> $reviewer changes to the reviewer
     */
    private function review(array $answer, array $reviewer = []): \Runio\Review\Verdict
    {
        $standIn = $this->dir . '-claude.php';
        file_put_contents($standIn, <<<'PHP'
            <?php
            $answer = json_decode((string) file_get_contents($argv[1]), true);
            file_put_contents($argv[2], json_encode([
                'arguments' => array_slice($argv, 3),
                'environment' => getenv(),
                'cwd' => getcwd(),
                'input' => stream_get_contents(STDIN),
            ]));
            if (isset($answer['sleep'])) {
                sleep($answer['sleep']);
            }
            if (isset($answer['exit'])) {
                fwrite(STDERR, "something broke\n");
                exit($answer['exit']);
            }
            if (!isset($answer['silent'])) {
                echo json_encode(['type' => 'system', 'subtype' => 'init']), "\n";
                echo json_encode(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'total_cost_usd' => 0.1, ...$answer]), "\n";
            }
            PHP);
        file_put_contents($this->dir . '-answer.json', json_encode($answer));

        if (is_dir($this->work)) {
            $this->remove($this->work);
        }
        $repository = new Repository($this->dir);
        $material = Material::prepare($repository, 'main', $this->head, $this->work);
        $command = [PHP_BINARY, $standIn, $this->dir . '-answer.json', $this->dir . '-seen.json'];

        return (new Reviewer($command))->review($reviewer + self::REVIEWER, $material, null);
    }

    /** @param list<string> $arguments */
    private function after(array $arguments, string $flag): string
    {
        $at = array_search($flag, $arguments, true);
        self::assertNotFalse($at, $flag . ' is missing');

        return $arguments[$at + 1];
    }

    private function git(string ...$arguments): void
    {
        $command = ['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', ...$arguments];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->dir, ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1', 'PATH' => (string) getenv('PATH'), 'HOME' => $this->dir]);
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), 'git ' . implode(' ', $arguments) . ': ' . $errors);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $this->remove($path . '/' . $entry);
        }
        rmdir($path);
    }
}
