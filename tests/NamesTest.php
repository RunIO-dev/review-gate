<?php

declare(strict_types=1);

namespace Runio\Review\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Runio\Review\Names;

final class NamesTest extends TestCase
{
    public function testNoneMeansNoName(): void
    {
        self::assertSame([], Names::read('none.'));
        self::assertSame([], Names::read(' None '));
    }

    public function testFunctionsWithTheirArguments(): void
    {
        self::assertSame(
            ['image(source, alt, caption, width)', 'markdown(text)'],
            Names::read('`image(source, alt, caption, width)`, `markdown(text)`.'),
        );
    }

    public function testEachNewArgumentIsANameOfItsOwn(): void
    {
        self::assertSame(
            ['configure(+uploadLimit)', 'table(+rowButtons)', 'table(+rowKey)'],
            Names::read('`table(+rowButtons, +rowKey)`, `configure(+uploadLimit)`'),
        );
    }

    public function testAClassAndItsMembers(): void
    {
        self::assertSame(
            ['Testing\ToolTester', 'Testing\ToolTester::$file', 'Testing\ToolTester::LIMIT', 'Testing\ToolTester::html()', 'Testing\ToolTester::open(file, user)'],
            Names::read('`Testing\ToolTester`, `Testing\ToolTester::open(file, user)`, `Testing\ToolTester::html()`, `Testing\ToolTester::$file`, `Testing\ToolTester::LIMIT`.'),
        );
    }

    public function testSpacesInsideAnEntryDoNotMatter(): void
    {
        self::assertSame(['form(content, button, key)'], Names::read('`form( content,button ,  key )`.'));
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        yield 'nothing' => [''];
        yield 'words around the names' => ['`table(+rowButtons)`. `type` takes area too.'];
        yield 'words in front' => ['maybe `slider(label)`.'];
        yield 'new and old arguments mixed' => ['`table(rows, +rowButtons)`.'];
        yield 'not a name' => ['`slider(label`.'];
        yield 'none and a name' => ['none, `slider(label)`.'];
        yield 'an empty entry' => ['``, `slider(label)`'];
        yield 'an argument twice' => ['`slider(label, label)`.'];
    }

    #[DataProvider('unreadable')]
    public function testALineThatCannotBeReadApprovesNothing(string $line): void
    {
        self::assertNull(Names::read($line));
    }
}
