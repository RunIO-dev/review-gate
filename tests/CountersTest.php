<?php

declare(strict_types=1);

namespace Runio\Review\Tests;

use PHPUnit\Framework\TestCase;
use Runio\Review\Counters;

final class CountersTest extends TestCase
{
    public function testCallsAreCountedByName(): void
    {
        $counts = Counters::ofPhp(<<<'PHP'
            <?php
            namespace Acme\Ui;

            final class Page
            {
                public function draw(string $label, string $file): string
                {
                    $safe = Text::escape($label) . \htmlspecialchars($label) . htmlspecialchars($file);
                    if (!hash_equals($this->token(), $label)) {
                        $this->page->note('no');
                    }

                    return $safe . basename($file);
                }
            }
            PHP);

        self::assertSame(2, $counts['htmlspecialchars']);
        self::assertSame(1, $counts['hash_equals']);
        self::assertSame(1, $counts['basename']);
        self::assertSame(1, $counts['Text::escape']);
        self::assertSame(1, $counts['->token']);
        self::assertSame(1, $counts['->note']);
        self::assertArrayNotHasKey('exec', $counts);
    }

    public function testWhatRunsOtherCodeIsCountedToo(): void
    {
        $counts = Counters::ofPhp(<<<'PHP'
            <?php
            $name = 'system';
            eval('1;');
            $out = `ls`;
            include $file;
            require_once __DIR__ . '/x.php';
            $name('ls');
            $object = new \ReflectionFunction('exec');
            EXEC('ls');
            PHP);

        self::assertSame(1, $counts['eval']);
        self::assertSame(1, $counts['backticks']);
        self::assertSame(2, $counts['include']);
        self::assertSame(1, $counts['include of a path that is worked out']);
        self::assertSame(1, $counts['(call by a variable)']);
        self::assertSame(1, $counts['new ReflectionFunction']);
        self::assertSame(1, $counts['exec'], 'a name of a function is not case sensitive');
    }

    public function testAnIncludeOfAFixedFileNextToTheCodeIsNotWorkedOut(): void
    {
        $counts = Counters::ofPhp(<<<'PHP'
            <?php
            require __DIR__ . '/_shop.php';
            require_once dirname(__DIR__) . '/vendor/autoload.php';
            include 'config.php';
            require dirname(__DIR__) . '/texts/' . $language . '.php';
            require func_get_arg(0);
            PHP);

        self::assertSame(5, $counts['include']);
        self::assertSame(2, $counts['include of a path that is worked out']);
    }

    public function testTextInACommentOrAStringIsNotACall(): void
    {
        $counts = Counters::ofPhp("<?php\n// exec('ls');\n\$text = 'eval(1); hash_equals';\n");

        self::assertSame([], $counts);
    }

    public function testAssertionsOfATestAreCountedTogether(): void
    {
        $counts = Counters::ofPhp(<<<'PHP'
            <?php
            final class ATest
            {
                public function testOne(): void
                {
                    self::assertSame(1, 1);
                    $this->assertTrue(true);
                    static::assertCount(1, [1]);
                    $this->expectException(\Error::class);
                    $this->helper();
                }
            }
            PHP);

        self::assertSame(4, $counts['(assertions)']);
    }

    public function testACodeThatPhpCannotReadCountsNothing(): void
    {
        self::assertNull(Counters::ofPhp('<?php function ( {'));
    }

    public function testPatternsInOtherText(): void
    {
        $counts = Counters::ofText(
            "el.innerHTML = html;\nfetch(url);\nfetch (other);\n// eval is not here\n",
            ['innerHTML' => '/\binnerHTML\b/', 'fetch' => '/\bfetch\s*\(/', 'eval' => '/\beval\s*\(/'],
        );

        self::assertSame(['innerHTML' => 1, 'fetch' => 2], $counts);
    }
}
