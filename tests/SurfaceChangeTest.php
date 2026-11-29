<?php

declare(strict_types=1);

namespace Runio\Review\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Runio\Review\Surface;
use Runio\Review\SurfaceChange;

final class SurfaceChangeTest extends TestCase
{
    private const BASE = 'function text(string $label, string $default = \'\', ?string $help = null): string { return \'\'; }';

    public function testTheSameCodeBreaksNothingAndBringsNothing(): void
    {
        $change = $this->change(self::BASE, self::BASE);

        self::assertSame([], $change->breaks());
        self::assertSame([], $change->added());
    }

    /** @return iterable<string, array{string, string}> */
    public static function breaking(): iterable
    {
        yield 'a function is gone' => ['function other(): void {}', '`text()` is gone'];
        yield 'an argument got another name' => [
            'function text(string $title, string $default = \'\', ?string $help = null): string { return \'\'; }',
            'arguments of `text()` changed',
        ];
        yield 'two arguments changed places' => [
            'function text(string $label, ?string $help = null, string $default = \'\'): string { return \'\'; }',
            'arguments of `text()` changed',
        ];
        yield 'a new argument in the middle' => [
            'function text(string $label, int $rows = 1, string $default = \'\', ?string $help = null): string { return \'\'; }',
            'arguments of `text()` changed',
        ];
        yield 'an argument is gone' => [
            'function text(string $label, string $default = \'\'): string { return \'\'; }',
            'arguments of `text()` changed',
        ];
        yield 'a new argument that must be given' => [
            'function text(string $label, string $default = \'\', ?string $help = null, string $key): string { return \'\'; }',
            '`text()` got the argument `key` without a default',
        ];
        yield 'an argument takes less than before' => [
            'function text(string $label, string $default = \'\', string $help = null): string { return \'\'; }',
            '`help` of `text()` took `null|string` and takes `string`',
        ];
        yield 'an argument lost its default' => [
            'function text(string $label, string $default, ?string $help = null): string { return \'\'; }',
            'the default of `default` of `text()` changed',
        ];
        yield 'a default has another value' => [
            'function text(string $label, string $default = \'-\', ?string $help = null): string { return \'\'; }',
            'the default of `default` of `text()` changed',
        ];
        yield 'another return type' => [
            'function text(string $label, string $default = \'\', ?string $help = null): ?string { return \'\'; }',
            '`text()` returned `string` and returns `null|string`',
        ];
    }

    #[DataProvider('breaking')]
    public function testAChangeThatBreaksCallers(string $head, string $expected): void
    {
        $breaks = $this->change(self::BASE, $head)->breaks();

        self::assertNotSame([], $breaks);
        self::assertStringContainsString($expected, implode("\n", $breaks));
    }

    public function testAnArgumentThatTakesMoreThanBeforeBreaksNothing(): void
    {
        $head = 'function text(string|int $label, string $default = \'\', ?string $help = null): string { return \'\'; }';
        $change = $this->change(self::BASE, $head);

        self::assertSame([], $change->breaks());
        self::assertSame([], $change->added());
    }

    public function testANewArgumentAtTheEndIsANameThatWasAdded(): void
    {
        $head = 'function text(string $label, string $default = \'\', ?string $help = null, ?string $key = null, bool $wide = false): string { return \'\'; }';
        $change = $this->change(self::BASE, $head);

        self::assertSame([], $change->breaks());
        self::assertSame(['text(+key)', 'text(+wide)'], $change->added());
    }

    public function testANewFunctionIsAddedWithItsArgumentsInTheirOrder(): void
    {
        $change = $this->change(self::BASE, self::BASE . "\nfunction slider(string \$label, int \$default = 0, ?string \$key = null): int { return 0; }");

        self::assertSame([], $change->breaks());
        self::assertSame(['slider(label, default, key)'], $change->added());
    }

    public function testANewClassIsAddedWithEachPublicMember(): void
    {
        $class = <<<'PHP'

            final class Probe
            {
                public const LIMIT = 3;
                public function __construct(public readonly string $file) {}
                public static function open(string $file, ?string $user = null): self { return new self($file); }
                public function press(string $label): void {}
            }
            PHP;
        $change = $this->change(self::BASE, self::BASE . $class);

        self::assertSame(
            ['Probe', 'Probe::$file', 'Probe::LIMIT', 'Probe::__construct(file)', 'Probe::open(file, user)', 'Probe::press(label)'],
            $change->added(),
        );
    }

    public function testAMemberThatIsGoneBreaks(): void
    {
        $base = "final class Upload { public string \$name = ''; public function rows(): array { return []; } }";
        $head = "final class Upload { public function lines(): array { return []; } }";
        $change = $this->change($base, $head);

        self::assertSame(['`Upload::$name` is gone', '`Upload::rows()` is gone'], $change->breaks());
        self::assertSame(['Upload::lines()'], $change->added());
    }

    public function testAPropertyThatChangedBreaks(): void
    {
        $base = 'final class Upload { public function __construct(public readonly string $name) {} }';
        $head = 'final class Upload { public function __construct(public string $name) {} }';

        self::assertSame(['`Upload::$name` changed'], $this->change($base, $head)->breaks());
    }

    public function testAMethodThatBecameStaticBreaks(): void
    {
        $base = 'final class Upload { public function rows(): array { return []; } }';
        $head = 'final class Upload { public static function rows(): array { return []; } }';

        self::assertSame(['`Upload::rows()` changed between static and not static'], $this->change($base, $head)->breaks());
    }

    private function change(string $base, string $head): SurfaceChange
    {
        $wrap = static fn (string $code): array => ['src/code.php' => "<?php\nnamespace Acme\\Ui;\n" . $code];

        return SurfaceChange::between(Surface::of($wrap($base), 'Acme\Ui'), Surface::of($wrap($head), 'Acme\Ui'));
    }
}
