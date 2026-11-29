<?php

declare(strict_types=1);

namespace Runio\Review\Tests;

use PHPUnit\Framework\TestCase;
use Runio\Review\Surface;
use Runio\Review\Unreadable;

final class SurfaceTest extends TestCase
{
    private const FUNCTIONS = <<<'PHP'
        <?php
        namespace Acme\Ui;

        /** Asks for a line of text. */
        function text(string $label, string $default = '', ?string $help = null): string { return ''; }

        function columns(callable ...$columns): void {}

        /** @internal Only the page calls this. */
        function plumbing(): void {}
        PHP;

    private const UPLOAD = <<<'PHP'
        <?php
        namespace Acme\Ui;

        /** A file that a user uploaded. */
        final class Upload
        {
            public const LARGEST = 10;
            private const SECRET = 1;
            public static int $count = 0;
            protected string $hidden = '';

            /** @internal Tools get their uploads from file_input(). */
            public function __construct(
                public readonly string $name,
                private readonly string $path,
                int $plain = 0,
            ) {
            }

            public function rows(?string $separator = null): array { return []; }
            public static function named(string $name): self { return new self($name, ''); }
            private function open(): void {}
            /** @internal */
            public function forTheKernel(): void {}
        }
        PHP;

    public function testAFunctionIsKnownByItsNameAndItsArguments(): void
    {
        $entries = Surface::of(['src/functions.php' => self::FUNCTIONS], 'Acme\Ui')->entries();

        self::assertSame(['columns', 'text'], array_keys($entries));
        self::assertSame(['label', 'default', 'help'], array_column($entries['text']['params'], 'name'));
        self::assertSame(['string'], $entries['text']['params'][0]['type']);
        self::assertSame(['null', 'string'], $entries['text']['params'][2]['type']);
        self::assertNull($entries['text']['params'][0]['default']);
        self::assertSame("''", $entries['text']['params'][1]['default']);
        self::assertSame(['string'], $entries['text']['return']);
        self::assertTrue($entries['columns']['params'][0]['variadic']);
    }

    public function testAFunctionMarkedInternalIsNotPublic(): void
    {
        $entries = Surface::of(['src/functions.php' => self::FUNCTIONS], 'Acme\Ui')->entries();

        self::assertArrayNotHasKey('plumbing', $entries);
    }

    public function testAClassBringsItsPublicMembersOnly(): void
    {
        $entries = Surface::of(['src/Upload.php' => self::UPLOAD], 'Acme\Ui')->entries();

        self::assertSame(
            ['Upload', 'Upload::$count', 'Upload::$name', 'Upload::LARGEST', 'Upload::named', 'Upload::rows'],
            array_keys($entries),
        );
        self::assertSame('class', $entries['Upload']['kind']);
        self::assertTrue($entries['Upload::$name']['readonly']);
        self::assertTrue($entries['Upload::$count']['static']);
        self::assertTrue($entries['Upload::named']['static']);
        self::assertSame(['separator'], array_column($entries['Upload::rows']['params'], 'name'));
    }

    public function testAnInternalConstructorStillGivesItsPublicProperties(): void
    {
        $entries = Surface::of(['src/Upload.php' => self::UPLOAD], 'Acme\Ui')->entries();

        self::assertArrayNotHasKey('Upload::__construct', $entries);
        self::assertArrayHasKey('Upload::$name', $entries);
        self::assertArrayNotHasKey('Upload::$path', $entries);
    }

    public function testAClassMarkedInternalBringsNothing(): void
    {
        $source = "<?php\nnamespace Acme\\Ui;\n/**\n * Draws.\n *\n * @internal\n */\nfinal class Chart { public function draw(): void {} }";

        self::assertSame([], Surface::of(['src/Chart.php' => $source], 'Acme\Ui')->entries());
    }

    public function testAnInterfaceAnEnumAndANamespaceBelow(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Acme\Ui\Session;

            interface Session
            {
                public function get(string $key, mixed $default = null): mixed;
            }

            enum Kind: string
            {
                case Native = 'native';
                public function label(): string { return ''; }
            }
            PHP;

        $entries = Surface::of(['src/Session/Session.php' => $source], 'Acme\Ui')->entries();

        self::assertSame(
            ['Session\Kind', 'Session\Kind::Native', 'Session\Kind::label', 'Session\Session', 'Session\Session::get'],
            array_keys($entries),
        );
        self::assertSame('interface', $entries['Session\Session']['kind']);
        self::assertSame('enum', $entries['Session\Kind']['kind']);
        self::assertSame('case', $entries['Session\Kind::Native']['kind']);
    }

    public function testATypeIsASortedListOfItsParts(): void
    {
        $source = "<?php\nnamespace Acme\\Ui;\nfunction f(iterable|\\Closure \$rows, \$anything, Upload|array|null \$file = null): never {}";
        $entries = Surface::of(['src/functions.php' => $source], 'Acme\Ui')->entries();

        self::assertSame(['\Closure', 'iterable'], $entries['f']['params'][0]['type']);
        self::assertSame(['(none)'], $entries['f']['params'][1]['type']);
        self::assertSame(['\Acme\Ui\Upload', 'array', 'null'], $entries['f']['params'][2]['type']);
        self::assertSame(['never'], $entries['f']['return']);
    }

    public function testAFileThatPhpCannotReadIsNotGuessed(): void
    {
        $this->expectException(Unreadable::class);
        $this->expectExceptionMessage('src/broken.php');

        Surface::of(['src/broken.php' => '<?php function ( {'], 'Acme\Ui');
    }
}
