<?php

declare(strict_types=1);

namespace Runio\Review\Tests;

use PHPUnit\Framework\TestCase;
use Runio\Review\Report;
use Runio\Review\Repository;
use Runio\Review\Risk;
use Runio\Review\Rules;

/** Each test makes a small repository with git, changes it on a branch and asks for the risk of that change. */
final class RiskTest extends TestCase
{
    private const RULES = [
        'namespace' => 'Acme\Ui',
        'surface' => ['src/**/*.php'],
        'roadmap' => 'ROADMAP.md',
        'paths' => [
            ['red', '.github/**', 'settings of the repository'],
            ['red', 'composer.json', 'what gets installed'],
            ['red', 'src/Guard.php', 'safety code'],
            ['red', 'tests/GuardTest.php', 'a test of the safety code'],
            ['amber', 'src/**', 'library code'],
            ['amber', 'resources/**', 'library code'],
            ['green', 'tests/**', 'tests'],
            ['green', 'e2e/**', 'browser tests'],
            ['green', 'site/**', 'website'],
            ['green', '*.md', 'documents'],
        ],
        'tests' => ['php' => ['tests/**/*Test.php'], 'script' => ['e2e/**/*.spec.mjs']],
        'php' => [
            [['src/**/*.php'], 'mayNotRise' => ['exec', 'eval', 'include', '(call by a variable)'], 'mayNotFall' => ['hash_equals', 'Text::escape']],
            ['tests/**/*.php', 'mayNotRise' => ['->markTestSkipped'], 'mayNotFall' => ['(assertions)']],
        ],
        'text' => [
            [['resources/*.js', '!resources/vendor.js'], 'mayNotRise' => ['innerHTML' => '/\binnerHTML\b/']],
            ['e2e/**/*.spec.mjs', 'mayNotRise' => ['a test that is left out' => '/\btest\.(skip|only|fixme)\b/']],
        ],
        'addedLines' => [
            ['**', '/-----BEGIN [A-Z ]*PRIVATE KEY-----/', 'a private key'],
            [['**', '!e2e/**'], '#/home/[a-z]#', 'a path of a home folder'],
            ['site/**/*.md', '/<script\b/i', 'a script in a page of the website'],
        ],
        'newHosts' => ['**', '!tests/**'],
        'largest' => ['paths' => ['src/**', 'resources/**'], 'lines' => 40],
    ];

    private const BASE = [
        'ROADMAP.md' => "# Roadmap\n\nWhat comes next.\n\n## Ready\n\n1. **R7: More inputs.** A slider. Names: `slider(label, default)`, `text(+key)`.\n2. **R4: Rows.** Names: none.\n\n## In review\n\nNothing yet.\n\n## Proposed\n\n- **R16: More.**\n",
        'README.md' => "# Acme\n\nSee https://example.com/docs for more.\n",
        'composer.json' => "{}\n",
        '.github/workflows/ci.yml' => "name: CI\n",
        'src/functions.php' => "<?php\nnamespace Acme\\Ui;\n\nfunction text(string \$label, string \$default = ''): string\n{\n    return Page::field(\$label, \$default);\n}\n",
        'src/Guard.php' => "<?php\nnamespace Acme\\Ui;\n\n/** @internal */\nfinal class Guard\n{\n    public static function local(string \$address): bool\n    {\n        return \$address === '127.0.0.1';\n    }\n}\n",
        'src/Text.php' => "<?php\nnamespace Acme\\Ui;\n\n/** @internal */\nfinal class Text\n{\n    public static function escape(string \$text): string\n    {\n        return htmlspecialchars(\$text);\n    }\n}\n",
        'src/Page.php' => "<?php\nnamespace Acme\\Ui;\n\n/** @internal */\nfinal class Page\n{\n    public static function field(string \$label, string \$default): string\n    {\n        if (!hash_equals(self::token(), \$_POST['_token'] ?? '')) {\n            return \$default;\n        }\n\n        return '<label>' . Text::escape(\$label) . '</label>';\n    }\n\n    private static function token(): string\n    {\n        return 'token';\n    }\n}\n",
        'resources/app.js' => "const page = document.querySelector('main');\npage.innerHTML = '';\n",
        'tests/PageTest.php' => "<?php\nnamespace Acme\\Ui\\Tests;\n\nfinal class PageTest extends \\PHPUnit\\Framework\\TestCase\n{\n    public function testAFieldHasALabel(): void\n    {\n        self::assertSame('a', 'a');\n        self::assertTrue(true);\n    }\n\n    public function testALabelIsEscaped(): void\n    {\n        self::assertStringNotContainsString('<b>', 'x');\n    }\n}\n",
        'tests/GuardTest.php' => "<?php\nnamespace Acme\\Ui\\Tests;\n\nfinal class GuardTest extends \\PHPUnit\\Framework\\TestCase\n{\n    public function testOnlyThisMachineComesIn(): void\n    {\n        self::assertTrue(true);\n    }\n}\n",
        'e2e/tests/page.spec.mjs' => "import { test } from '@playwright/test';\n\ntest('a field is shown', async () => {});\ntest('a label is escaped', async () => {});\n",
        'site/index.md' => "# Acme\n\nA page.\n",
    ];

    private const SLIDER = "\nfunction slider(string \$label, int \$default = 0): int\n{\n    return \$default;\n}\n";

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/review-risk-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->git('init', '--quiet', '--initial-branch=main');
        $this->write(self::BASE);
        $this->git('add', '--all');
        $this->git('commit', '--quiet', '-m', 'base');
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
    }

    public function testAChangeOfADocumentIsGreen(): void
    {
        $report = $this->risk(['README.md' => "# Acme\n\nSee https://example.com/docs for more.\n\nA new line.\n", 'site/index.md' => "# Acme\n\nA better page.\n"]);

        self::assertSame('green', $report->class, $report->text());
        self::assertSame([], $report->reasons);
        self::assertNull($report->item);
    }

    public function testLibraryCodeThatKeepsItsPublicNamesIsAmber(): void
    {
        $report = $this->risk(['src/functions.php' => str_replace('return Page::field', '$label = trim($label);' . "\n    return Page::field", self::BASE['src/functions.php'])]);

        self::assertSame('amber', $report->class, $report->text());
    }

    public function testANewNameWithoutAnItemOfTheRoadmapIsRed(): void
    {
        $report = $this->risk(['src/functions.php' => self::BASE['src/functions.php'] . self::SLIDER]);

        $this->assertRed($report, '`slider(label, default)` is new, and this pull request takes no item of the roadmap');
    }

    public function testTheNamesOfTheItemThatThePullRequestTakesAreAmber(): void
    {
        $report = $this->risk($this->withItem([
            'src/functions.php' => str_replace("string \$default = ''): string", "string \$default = '', ?string \$key = null): string", self::BASE['src/functions.php']) . self::SLIDER,
        ]));

        self::assertSame('amber', $report->class, $report->text());
        self::assertSame('R7', $report->item);
    }

    public function testANameThatTheItemDoesNotApproveIsRed(): void
    {
        $report = $this->risk($this->withItem([
            'src/functions.php' => str_replace("string \$default = ''): string", "string \$default = '', ?string \$key = null): string", self::BASE['src/functions.php'])
                . str_replace('int $default = 0)', 'int $default = 0, int $step = 1)', self::SLIDER),
        ]));

        $this->assertRed($report, '`slider(label, default, step)` is not among the names of R7');
        $this->assertRed($report, '`slider(label, default)` is among the names of R7 and is missing');
    }

    public function testAnItemThatIsNotFinishedIsRed(): void
    {
        $report = $this->risk($this->withItem(['src/functions.php' => self::BASE['src/functions.php'] . self::SLIDER]));

        $this->assertRed($report, '`text(+key)` is among the names of R7 and is missing');
    }

    public function testAnArgumentThatIsGoneIsRed(): void
    {
        $report = $this->risk(['src/functions.php' => str_replace(", string \$default = ''", '', str_replace(', $default', ", ''", self::BASE['src/functions.php']))]);

        $this->assertRed($report, 'arguments of `text()` changed');
    }

    public function testAChangeOfTheRoadmapThatIsNotAMoveIsRed(): void
    {
        $report = $this->risk(['ROADMAP.md' => str_replace('`slider(label, default)`', '`slider(label, default, step)`', self::BASE['ROADMAP.md'])]);

        $this->assertRed($report, 'the text of R7 changed');
    }

    public function testSettingsSafetyCodeAndItsTestsAreRed(): void
    {
        $this->assertRed($this->risk(['.github/workflows/ci.yml' => "name: Other\n"]), 'settings of the repository');
        $this->assertRed($this->risk(['composer.json' => "{\"require\": {}}\n"]), 'what gets installed');
        $this->assertRed($this->risk(['src/Guard.php' => str_replace("'127.0.0.1'", "'127.0.0.2'", self::BASE['src/Guard.php'])]), 'safety code');
        $this->assertRed($this->risk(['tests/GuardTest.php' => str_replace('assertTrue(true)', 'assertTrue(!false)', self::BASE['tests/GuardTest.php'])]), 'a test of the safety code');
    }

    public function testAPathThatNoRuleNamesIsRed(): void
    {
        $this->assertRed($this->risk(['tools/deploy.sh' => "#!/bin/sh\n"]), 'no rule names this path');
    }

    public function testALinkAndAFileThatMayRunAreRed(): void
    {
        symlink('/etc/hostname', $this->dir . '/site/host.md');
        $this->assertRed($this->risk([]), 'a link to another file');

        file_put_contents($this->dir . '/tests/run.php', "<?php\n");
        chmod($this->dir . '/tests/run.php', 0755);
        $this->assertRed($this->risk([]), 'a file that may be run');
    }

    public function testAFileThatIsNotTextIsRed(): void
    {
        $this->assertRed($this->risk(['site/shot.png' => "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0"]), 'not text');
    }

    public function testATestThatIsGoneIsRed(): void
    {
        $report = $this->risk(['tests/PageTest.php' => str_replace('testALabelIsEscaped', 'testALabelIsThere', self::BASE['tests/PageTest.php'])]);

        $this->assertRed($report, 'the test `testALabelIsEscaped` is gone');
    }

    public function testATestFileThatIsGoneIsRed(): void
    {
        $this->assertRed($this->risk(['tests/PageTest.php' => null]), 'the test `testAFieldHasALabel` is gone');
    }

    public function testABrowserTestThatIsGoneIsRed(): void
    {
        $report = $this->risk(['e2e/tests/page.spec.mjs' => "import { test } from '@playwright/test';\n\ntest('a field is shown', async () => {});\n"]);

        $this->assertRed($report, 'the test `a label is escaped` is gone');
    }

    public function testFewerAssertionsInATestFileAreRed(): void
    {
        $report = $this->risk(['tests/PageTest.php' => str_replace("        self::assertTrue(true);\n", '', self::BASE['tests/PageTest.php'])]);

        $this->assertRed($report, '`(assertions)` went from 3 to 2');
    }

    public function testATestThatIsLeftOutIsRed(): void
    {
        $skipped = str_replace("self::assertSame('a', 'a');", "\$this->markTestSkipped('later'); self::assertSame('a', 'a');", self::BASE['tests/PageTest.php']);
        $this->assertRed($this->risk(['tests/PageTest.php' => $skipped]), '`->markTestSkipped` went from 0 to 1');

        $script = str_replace("test('a label is escaped'", "test.skip('a label is escaped'", self::BASE['e2e/tests/page.spec.mjs']);
        $this->assertRed($this->risk(['e2e/tests/page.spec.mjs' => $script]), '`a test that is left out` went from 0 to 1');
    }

    public function testACallThatTheLibraryHasNoUseForIsRed(): void
    {
        $report = $this->risk(['src/functions.php' => str_replace('return Page::field', "exec('ls');\n    return Page::field", self::BASE['src/functions.php'])]);

        $this->assertRed($report, '`exec` went from 0 to 1');
    }

    public function testASafetyCallThatWentAwayIsRed(): void
    {
        $report = $this->risk(['src/Page.php' => str_replace('Text::escape($label)', '$label', self::BASE['src/Page.php'])]);

        $this->assertRed($report, '`Text::escape` went from 1 to 0');
    }

    public function testMoreOfAWatchedCallInTheBrowserScriptIsRed(): void
    {
        $report = $this->risk(['resources/app.js' => self::BASE['resources/app.js'] . "page.innerHTML = location.hash;\n"]);

        $this->assertRed($report, '`innerHTML` went from 1 to 2');
    }

    public function testASecretAndAHomeFolderInANewLineAreRed(): void
    {
        $this->assertRed($this->risk(['tests/key.md' => "-----BEGIN OPENSSH PRIVATE KEY-----\n"]), 'a private key');
        $this->assertRed($this->risk(['README.md' => self::BASE['README.md'] . "Run it from /home/someone/project.\n"]), 'a path of a home folder');
    }

    public function testTheSameInTheMessageOfACommitIsRed(): void
    {
        $page = ['site/index.md' => "# Acme\n\nA better page.\n"];

        $this->assertRed($this->risk($page, "docs: a better page\n\nTried in /home/someone/project."), 'a path of a home folder in the message of a commit');
        self::assertSame('green', $this->risk($page, 'docs: a better page')->class);
    }

    public function testARuleForSomePathsSaysNothingAboutAMessage(): void
    {
        $report = $this->risk(['site/index.md' => "# Acme\n\nA better page.\n"], 'docs: say what <script setup> is for');

        self::assertSame('green', $report->class, $report->text());
    }

    public function testAPrivateWordIsRedInALineInANameAndInAMessage(): void
    {
        $rules = (new Rules(self::RULES))->withPrivateWords(['/\\bharbour\\b/i']);
        $page = ['site/index.md' => "# Acme\n\nA better page.\n"];

        $this->assertRed($this->risk(['site/index.md' => "# Acme\n\nIt runs on Harbour.\n"], 'change', $rules), 'site/index.md: a private word in a new line');
        $this->assertRed($this->risk(['tests/harbour/note.md' => "A note.\n"], 'change', $rules), 'tests/harbour/note.md: a private word in the name of a file');
        $this->assertRed($this->risk($page, "docs: a better page\n\nTried on harbour.", $rules), 'a private word in the message of a commit');
        self::assertSame('green', $this->risk($page, 'docs: a better page for the harbours', $rules)->class);
    }

    public function testAFolderMayBeCalledLikeAPathOfAMachine(): void
    {
        $report = $this->risk(['tests/home/someone/note.md' => "A note.\n"]);

        self::assertSame('green', $report->class, $report->text());
    }

    public function testAFileThatGoesAwayIsNotJudgedByItsName(): void
    {
        $this->write(['tests/harbour/note.md' => "A note.\n"]);
        $this->git('add', '--all');
        $this->git('commit', '--quiet', '-m', 'the base has it already');

        $report = $this->risk(['tests/harbour/note.md' => null], 'change', (new Rules(self::RULES))->withPrivateWords(['/\\bharbour\\b/i']));

        self::assertStringNotContainsString('a private word', $report->text());
    }

    public function testAReasonIsSaidOnce(): void
    {
        $rules = (new Rules(self::RULES))->withPrivateWords(['/alpha/', '/beta/']);

        $report = $this->risk(['site/index.md' => "# Acme\n\nFrom alpha to beta.\n"], 'change', $rules);

        self::assertSame('red', $report->class);
        self::assertSame(1, substr_count($report->text(), 'a private word in a new line'), $report->text());
    }

    public function testALineThatWasThereBeforeIsNotJudgedAgain(): void
    {
        $this->write(['README.md' => self::BASE['README.md'] . "Run it from /home/someone/project.\n"]);
        $this->git('commit', '--quiet', '--all', '-m', 'the base has it already');

        $report = $this->risk(['site/index.md' => "# Acme\n\nA better page.\n"]);

        self::assertSame('green', $report->class, $report->text());
    }

    public function testAScriptInAPageOfTheWebsiteIsRed(): void
    {
        $this->assertRed($this->risk(['site/index.md' => "# Acme\n\n<script setup>\nimport x from 'y'\n</script>\n"]), 'a script in a page of the website');
    }

    public function testALinkToASiteThatTheRepositoryDidNotKnowIsRed(): void
    {
        $this->assertRed($this->risk(['site/index.md' => "# Acme\n\nMore at https://docs.somewhere-else.io/page.\n"]), 'docs.somewhere-else.io');

        $known = $this->risk(['site/index.md' => "# Acme\n\nMore at https://example.com/other.\n"]);
        self::assertSame('green', $known->class, $known->text());
    }

    public function testANameThatCanBeNoRealSiteIsNotALink(): void
    {
        $report = $this->risk(['site/index.md' => "# Acme\n\nOpen http://localhost:8766, http://127.0.0.1:8000 or https://shop.example/orders, and see https://docs.example.org.\n"]);

        self::assertSame('green', $report->class, $report->text());
    }

    public function testWhereARuleLeavesAPathOutNothingIsJudged(): void
    {
        $inATest = $this->risk(['tests/PageTest.php' => str_replace("'<b>', 'x'", "'<b>', 'https://attacker.net/x'", self::BASE['tests/PageTest.php'])]);
        self::assertSame('green', $inATest->class, $inATest->text());

        $inABrowserTest = $this->risk(['e2e/tests/page.spec.mjs' => self::BASE['e2e/tests/page.spec.mjs'] . "// runs in /home/runner/work\n"]);
        self::assertSame('green', $inABrowserTest->class, $inABrowserTest->text());
    }

    public function testAVeryLargeChangeOfLibraryCodeIsRed(): void
    {
        $lines = '';
        for ($i = 0; $i < 45; $i++) {
            $lines .= "    \$label .= '$i';\n";
        }
        $report = $this->risk(['src/functions.php' => str_replace('    return Page::field', $lines . '    return Page::field', self::BASE['src/functions.php'])]);

        $this->assertRed($report, '45 new lines, more than 40');
    }

    public function testLibraryCodeThatPhpCannotReadIsRed(): void
    {
        $this->assertRed($this->risk(['src/functions.php' => "<?php\nfunction ( {\n"]), 'src/functions.php cannot be read as PHP');
    }

    public function testABranchThatDoesNotStartAtTheTipIsRed(): void
    {
        $this->git('switch', '--quiet', '-c', 'change');
        $this->write(['site/index.md' => "# Acme\n\nA better page.\n"]);
        $this->git('commit', '--quiet', '--all', '-m', 'change');
        $this->git('switch', '--quiet', 'main');
        $this->write(['README.md' => "# Acme\n\nSee https://example.com/docs.\n"]);
        $this->git('commit', '--quiet', '--all', '-m', 'main moved');

        $report = (new Risk(new Repository($this->dir), new Rules(self::RULES)))->assess('main', 'change');

        $this->assertRed($report, 'does not start at the tip');
    }

    public function testNothingOfThePullRequestIsRun(): void
    {
        $marker = $this->dir . '/ran';
        $report = $this->risk([
            'src/functions.php' => str_replace('<?php', "<?php\nfile_put_contents(" . var_export($marker, true) . ", 'x');", self::BASE['src/functions.php']),
            'tests/PageTest.php' => str_replace('<?php', "<?php\nfile_put_contents(" . var_export($marker, true) . ", 'x');", self::BASE['tests/PageTest.php']),
        ]);

        self::assertFileDoesNotExist($marker);
        self::assertContains($report->class, ['amber', 'red']);
    }

    public function testTheReportSaysWhyInPlainLines(): void
    {
        $report = $this->risk(['composer.json' => "{\"require\": {}}\n", 'site/index.md' => "# Acme\n\nA better page.\n"]);

        self::assertStringContainsString('risk: red', $report->text());
        self::assertStringContainsString('composer.json', $report->text());
        self::assertSame('red', $report->toArray()['class']);
        self::assertSame(['composer.json' => 'red', 'site/index.md' => 'green'], $report->toArray()['files']);
    }

    /** @param array<string, string> $files */
    private function withItem(array $files): array
    {
        $roadmap = str_replace(
            ["1. **R7: More inputs.** A slider. Names: `slider(label, default)`, `text(+key)`.\n2. **R4:", 'Nothing yet.'],
            ['1. **R4:', '- **R7: More inputs.** A slider. Names: `slider(label, default)`, `text(+key)`. Pull request [#9](https://example.com/9).'],
            self::BASE['ROADMAP.md'],
        );

        return $files + ['ROADMAP.md' => $roadmap];
    }

    /**
     * @param array<string, ?string> $files   what the branch changes: a path and its new content, or null to delete it
     * @param string                 $message what the commit says about itself
     * @param ?Rules                 $rules   other rules than those of this test
     */
    private function risk(array $files, string $message = 'change', ?Rules $rules = null): Report
    {
        $branch = 'change-' . bin2hex(random_bytes(3));
        $this->git('switch', '--quiet', '-c', $branch, 'main');
        $this->write($files);
        $this->git('add', '--all');
        $this->git('commit', '--quiet', '--allow-empty', '-m', $message);
        $report = (new Risk(new Repository($this->dir), $rules ?? new Rules(self::RULES)))->assess('main', $branch);
        $this->git('switch', '--quiet', 'main');

        return $report;
    }

    private function assertRed(Report $report, string $expected): void
    {
        self::assertSame('red', $report->class, $report->text());
        self::assertStringContainsString($expected, $report->text());
    }

    /** @param array<string, ?string> $files */
    private function write(array $files): void
    {
        foreach ($files as $path => $content) {
            $file = $this->dir . '/' . $path;
            if ($content === null) {
                unlink($file);
                continue;
            }
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0700, true);
            }
            file_put_contents($file, $content);
        }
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
