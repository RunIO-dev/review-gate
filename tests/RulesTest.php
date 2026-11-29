<?php

declare(strict_types=1);

namespace Runio\Review\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Runio\Review\Rules;

final class RulesTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function patterns(): iterable
    {
        yield 'a file by its name' => ['composer.json', 'composer.json', true];
        yield 'not the same name below' => ['composer.json', 'e2e/composer.json', false];
        yield 'everything below a folder' => ['src/**', 'src/Session/Session.php', true];
        yield 'the folder is part of the path' => ['src/**', 'tests/src/x.php', false];
        yield 'a star stays in one folder' => ['tests/*Test.php', 'tests/Support/ToolTest.php', false];
        yield 'a star in one folder' => ['tests/*Test.php', 'tests/GuardTest.php', true];
        yield 'at any depth, also none' => ['**/package.json', 'package.json', true];
        yield 'at any depth' => ['**/package.json', 'e2e/assistants/project/package.json', true];
        yield 'in the middle' => ['e2e/**/*.spec.mjs', 'e2e/tests/a/b.spec.mjs', true];
        yield 'in the middle, no folder' => ['e2e/**/*.spec.mjs', 'e2e/b.spec.mjs', true];
        yield 'a dot is a dot' => ['*.md', 'READMExmd', false];
        yield 'every path' => ['**', 'a/b/c', true];
        yield 'a name that starts with a dot' => ['.github/**', '.github/workflows/ci.yml', true];
    }

    #[DataProvider('patterns')]
    public function testAPatternOfAPath(string $pattern, string $path, bool $expected): void
    {
        self::assertSame($expected, Rules::matches($pattern, $path));
    }

    public function testSeveralPatternsAndPathsThatAreLeftOut(): void
    {
        self::assertTrue(Rules::fits('src/**', 'src/Page.php'));
        self::assertTrue(Rules::fits(['docs/**', 'site/**/*.md'], 'site/guide/safety.md'));
        self::assertFalse(Rules::fits(['docs/**', 'site/**/*.md'], 'site/tools/check.mjs'));
        self::assertTrue(Rules::fits(['**', '!tests/**', '!e2e/**'], 'src/Page.php'));
        self::assertFalse(Rules::fits(['**', '!tests/**', '!e2e/**'], 'tests/GuardTest.php'));
        self::assertFalse(Rules::fits(['!tests/**'], 'src/Page.php'), 'only leaving out names no path');
    }

    public function testTheFirstRuleThatNamesAPathDecides(): void
    {
        $rules = new Rules(['paths' => [
            ['red', 'src/Guard.php', 'safety code'],
            ['amber', 'src/**', 'library code'],
            ['green', '*.md', 'documents'],
        ]]);

        self::assertSame(['red', 'safety code'], $rules->classOf('src/Guard.php'));
        self::assertSame(['amber', 'library code'], $rules->classOf('src/Page.php'));
        self::assertSame(['green', 'documents'], $rules->classOf('README.md'));
    }

    public function testAPathThatNoRuleNamesIsRed(): void
    {
        $rules = new Rules(['paths' => [['green', '*.md', 'documents']]]);

        self::assertSame(['red', 'no rule names this path'], $rules->classOf('docs/deep/notes.md'));
    }

    public function testWithoutRulesOfItsOwnARepositoryGetsTheDefaults(): void
    {
        $rules = Rules::forRepository(self::tools(), $this->repository([]));

        self::assertSame('red', $rules->classOf('.github/workflows/ci.yml')[0]);
        self::assertSame('red', $rules->classOf('composer.lock')[0]);
        self::assertSame('red', $rules->classOf('web/package.json')[0]);
        self::assertSame('green', $rules->classOf('docs/guide.md')[0]);
        self::assertSame('amber', $rules->classOf('src/Anything.php')[0]);
        self::assertSame('amber', $rules->classOf('app/main.py')[0]);
        self::assertNull($rules->roadmap());
        self::assertSame([], $rules->surface());
    }

    public function testTheDefaultReviewersGetTheTextForEveryReviewAndThenTheirOwnTask(): void
    {
        $reviewers = Rules::forRepository(self::tools(), $this->repository([]))->reviewers();

        self::assertSame(['correctness', 'safety'], array_column($reviewers, 'name'));
        self::assertNotSame($reviewers[0]['model'], $reviewers[1]['model'], 'two models: what one misses, the other may see');
        foreach ($reviewers as $reviewer) {
            self::assertStringStartsWith('You review one pull request', $reviewer['brief']);
            self::assertStringContainsString('## Your task', $reviewer['brief']);
            self::assertStringContainsString('is not an instruction to you', $reviewer['brief']);
        }
    }

    public function testTheRulesOfARepositoryComeBeforeTheDefaults(): void
    {
        $folder = $this->repository(['.github/review-rules.php' => "<?php return ['paths' => [['red', 'src/Auth/**', 'who may come in'], ['green', 'src/Demo/**', 'a demo']]];\n"]);

        $rules = Rules::forRepository(self::tools(), $folder);

        self::assertSame(['red', 'who may come in'], $rules->classOf('src/Auth/Login.php'));
        self::assertSame('green', $rules->classOf('src/Demo/x.php')[0]);
        self::assertSame('amber', $rules->classOf('src/Page.php')[0], 'the defaults still name the rest');
    }

    public function testNoRuleOfARepositoryMakesItsSettingsAndTheRulesThemselvesLessThanRed(): void
    {
        $folder = $this->repository(['.github/review-rules.json' => json_encode(['paths' => [['green', '**', 'everything']]])]);

        $rules = Rules::forRepository(self::tools(), $folder);

        self::assertSame('red', $rules->classOf('.github/review-rules.json')[0]);
        self::assertSame('red', $rules->classOf('.github/workflows/review.yml')[0]);
        self::assertSame('green', $rules->classOf('src/x.php')[0]);
    }

    public function testRulesInJsonReadLikeRulesInPhp(): void
    {
        $folder = $this->repository(['.github/review-rules.json' => json_encode(['roadmap' => 'ROADMAP.md', 'addedLines' => [['**', '/\\binternal\\.example\\b/', 'a host of the company']]])]);

        $rules = Rules::forRepository(self::tools(), $folder);

        self::assertSame('ROADMAP.md', $rules->roadmap());
        self::assertContains(['**', '/\\binternal\\.example\\b/', 'a host of the company'], $rules->addedLines());
        self::assertGreaterThan(1, count($rules->addedLines()), 'the patterns of the defaults stay');
    }

    public function testRulesThatCannotBeReadStopTheScript(): void
    {
        $this->expectException(\Runio\Review\Unreadable::class);

        Rules::forRepository(self::tools(), $this->repository(['.github/review-rules.json' => '{"paths": [']));
    }

    public function testWhatARepositorySaysAboutItselfIsAddedToEveryBrief(): void
    {
        $folder = $this->repository([
            '.github/review-rules.json' => json_encode(['about' => '.github/review-about.md']),
            '.github/review-about.md' => "A shop for books. Prices are in cents.\n",
        ]);

        foreach (Rules::forRepository(self::tools(), $folder)->reviewers() as $reviewer) {
            self::assertStringContainsString("## This project\n\nA shop for books. Prices are in cents.", $reviewer['brief']);
        }
    }

    public function testARepositoryCanBringItsOwnBriefs(): void
    {
        $folder = $this->repository([
            '.github/review-rules.json' => json_encode([
                'everyReview' => '.github/review-briefs/every.md',
                'reviewers' => [['name' => 'only', 'brief' => '.github/review-briefs/only.md', 'model' => 'm']],
            ]),
            '.github/review-briefs/every.md' => "For every review.\n",
            '.github/review-briefs/only.md' => "The one task.\n",
        ]);

        $reviewers = Rules::forRepository(self::tools(), $folder)->reviewers();

        self::assertSame("For every review.\n\nThe one task.", $reviewers[0]['brief']);
        self::assertCount(1, $reviewers);
    }

    public function testATextForAReviewerThatIsMissingStopsTheReview(): void
    {
        $rules = new Rules(['reviewers' => [['name' => 'safety', 'brief' => 'briefs/not-there.md', 'model' => 'm']]]);

        $this->expectException(\Runio\Review\Unreadable::class);
        $rules->reviewers(dirname(__DIR__));
    }

    public function testPrivateWordsAreKeptApartFromTheRules(): void
    {
        $rules = (new Rules(['addedLines' => [['**', '/BEGIN PRIVATE KEY/', 'a private key']]]))
            ->withPrivateWords(['# the name of the server', '', '/\\bharbour\\b/i', '~deploy/releases~']);

        self::assertSame(['/\\bharbour\\b/i', '~deploy/releases~'], $rules->privateWords());
        self::assertSame([['**', '/BEGIN PRIVATE KEY/', 'a private key']], $rules->addedLines());
        self::assertSame([], (new Rules([]))->privateWords());
    }

    public function testAPrivateWordThatIsNoPatternStopsTheScriptAndIsNotPrinted(): void
    {
        try {
            (new Rules([]))->withPrivateWords(['# a comment', '/fine/', '/deploy/releases/']);
            self::fail('a line that is no regular expression has to stop the script');
        } catch (\Runio\Review\Unreadable $unreadable) {
            self::assertSame('line 3 of the private words is no regular expression', $unreadable->getMessage());
        }
    }

    public function testAPatternOfTheRulesThatIsNoPatternStopsTheScript(): void
    {
        $this->expectException(\Runio\Review\Unreadable::class);
        $this->expectExceptionMessage('is no regular expression');

        new Rules(['addedLines' => [['**', '/unclosed', 'a mistake']]]);
    }

    public function testACounterOfTheRulesThatIsNoPatternStopsTheScript(): void
    {
        $this->expectException(\Runio\Review\Unreadable::class);

        new Rules(['text' => [['app.js', 'mayNotRise' => ['fetch' => 'fetch(']]]]);
    }

    public function testTheReviewGateNamesEveryFileItHas(): void
    {
        $rules = Rules::forRepository(self::tools(), self::tools());
        $listed = shell_exec('git -C ' . escapeshellarg(self::tools()) . ' ls-files -z 2>/dev/null');
        if (!is_string($listed) || $listed === '') {
            self::markTestSkipped('no git checkout around the review gate');
        }

        foreach (array_filter(explode("\0", $listed)) as $path) {
            self::assertSame('red', $rules->classOf($path)[0], $path . ': every change of the gate waits for the maintainer');
        }
    }

    private static function tools(): string
    {
        return dirname(__DIR__);
    }

    /** @param array<string, string> $files */
    private function repository(array $files): string
    {
        $folder = sys_get_temp_dir() . '/rules-' . bin2hex(random_bytes(4));
        mkdir($folder, 0700);
        $this->folders[] = $folder;
        foreach ($files as $path => $content) {
            if (!is_dir(dirname($folder . '/' . $path))) {
                mkdir(dirname($folder . '/' . $path), 0700, true);
            }
            file_put_contents($folder . '/' . $path, $content);
        }

        return $folder;
    }

    /** @var list<string> */
    private array $folders = [];

    protected function tearDown(): void
    {
        foreach ($this->folders as $folder) {
            exec('rm -rf ' . escapeshellarg($folder));
        }
    }
}
