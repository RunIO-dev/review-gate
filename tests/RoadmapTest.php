<?php

declare(strict_types=1);

namespace Runio\Review\Tests;

use PHPUnit\Framework\TestCase;
use Runio\Review\Roadmap;

final class RoadmapTest extends TestCase
{
    private const BASE = <<<'MD'
        # Roadmap

        What comes next.

        ## Ready

        Approved, in this order.

        1. **R2: Try a tool in a unit test.** Fill inputs. Names: `Testing\ToolTester`, `Testing\ToolTester::open(file, user)`.
        2. **R4: A button in every row.** One step less. Names: `table(+rowButtons)`.
        3. **R14: Recipes for php-fpm**, tried in CI. Names: none.
        4. **R9: Stricter uploads.** No line of names here.

        ## In review

        - **R18: A failed state in the export.** It cannot fail yet. Names: none. Pull request [#2](https://example.com/2).

        ## Proposed

        - **R16: The website published by CI.**

        ## Not planned

        - **A queue.**

        MD;

    public function testItemsAreReadInTheirOrder(): void
    {
        $roadmap = Roadmap::read(self::BASE);

        self::assertSame(['R2', 'R4', 'R14', 'R9'], $roadmap->ready());
        self::assertSame(['R18'], $roadmap->inReview());
    }

    public function testTheNamesOfAnItem(): void
    {
        $roadmap = Roadmap::read(self::BASE);

        self::assertSame(['Testing\ToolTester', 'Testing\ToolTester::open(file, user)'], $roadmap->names('R2'));
        self::assertSame(['table(+rowButtons)'], $roadmap->names('R4'));
        self::assertSame([], $roadmap->names('R14'));
        self::assertNull($roadmap->names('R9'), 'no line of names approves nothing');
        self::assertNull($roadmap->names('R99'));
    }

    public function testNamesInAnItemInReviewEndBeforeTheLinkToItsPullRequest(): void
    {
        self::assertSame([], Roadmap::read(self::BASE)->names('R18'));
    }

    public function testNothingChanged(): void
    {
        $move = Roadmap::read(self::BASE)->movedBy(Roadmap::read(self::BASE));

        self::assertSame([], $move->problems);
        self::assertNull($move->item);
        self::assertSame([], $move->takenOff);
    }

    public function testTheFirstItemMovesToInReview(): void
    {
        $move = Roadmap::read(self::BASE)->movedBy(Roadmap::read($this->moved(' Pull request [#5](https://example.com/5).')));

        self::assertSame([], $move->problems);
        self::assertSame('R2', $move->item);
    }

    public function testAMergedItemIsTakenOffInTheSameChange(): void
    {
        $head = str_replace(
            "- **R18: A failed state in the export.** It cannot fail yet. Names: none. Pull request [#2](https://example.com/2).\n",
            '',
            $this->moved(''),
        );
        $move = Roadmap::read(self::BASE)->movedBy(Roadmap::read($head));

        self::assertSame([], $move->problems);
        self::assertSame('R2', $move->item);
        self::assertSame(['R18'], $move->takenOff);
    }

    public function testTheLastItemInReviewLeavesNothingYet(): void
    {
        $head = str_replace(
            '- **R18: A failed state in the export.** It cannot fail yet. Names: none. Pull request [#2](https://example.com/2).',
            'Nothing yet.',
            self::BASE,
        );
        $move = Roadmap::read(self::BASE)->movedBy(Roadmap::read($head));

        self::assertSame([], $move->problems);
        self::assertSame(['R18'], $move->takenOff);
    }

    public function testOnlyTheFirstItemMayMove(): void
    {
        $head = str_replace("2. **R4: A button in every row.** One step less. Names: `table(+rowButtons)`.\n", '', self::BASE);
        $head = str_replace('- **R18:', "- **R4: A button in every row.** One step less. Names: `table(+rowButtons)`.\n- **R18:", $head);
        $move = Roadmap::read(self::BASE)->movedBy(Roadmap::read($head));

        self::assertNotSame([], $move->problems);
        self::assertNull($move->item);
    }

    public function testAnItemMayNotVanish(): void
    {
        $head = str_replace("1. **R2: Try a tool in a unit test.** Fill inputs. Names: `Testing\\ToolTester`, `Testing\\ToolTester::open(file, user)`.\n", '', self::BASE);
        $move = Roadmap::read(self::BASE)->movedBy(Roadmap::read($head));

        self::assertNotSame([], $move->problems);
    }

    public function testTheNamesOfAnItemMayNotChange(): void
    {
        $head = str_replace('`table(+rowButtons)`', '`table(+rowButtons, +rowLinks)`', self::BASE);
        $move = Roadmap::read(self::BASE)->movedBy(Roadmap::read($head));

        self::assertSame(['the text of R4 changed'], $move->problems);
    }

    public function testTheMovedItemKeepsItsTextAndItsNames(): void
    {
        $head = str_replace('`Testing\ToolTester::open(file, user)`', '`Testing\ToolTester::open(file)`', $this->moved(''));
        $move = Roadmap::read(self::BASE)->movedBy(Roadmap::read($head));

        self::assertSame(['the text of R2 changed'], $move->problems);
    }

    public function testANewItemIsTheMaintainers(): void
    {
        $head = str_replace('4. **R9:', "4. **R30: Something new.** Names: `anything()`.\n5. **R9:", self::BASE);
        $move = Roadmap::read(self::BASE)->movedBy(Roadmap::read($head));

        self::assertNotSame([], $move->problems);
    }

    public function testTheRestOfTheRoadmapIsTheMaintainers(): void
    {
        foreach (['What comes next.' => 'What may come.', 'Approved, in this order.' => 'In any order.', '**R16: The website' => '**R16: A website', '**A queue.**' => '**A worker.**'] as $from => $to) {
            $move = Roadmap::read(self::BASE)->movedBy(Roadmap::read(str_replace($from, $to, self::BASE)));

            self::assertNotSame([], $move->problems, $from);
        }
    }

    /** The roadmap after the weekly run took R2: out of "Ready", the rest numbered again, into "In review". */
    private function moved(string $suffix): string
    {
        $item = '**R2: Try a tool in a unit test.** Fill inputs. Names: `Testing\ToolTester`, `Testing\ToolTester::open(file, user)`.';
        $head = str_replace('1. ' . $item . "\n", '', self::BASE);
        $head = str_replace(['2. **R4', '3. **R14', '4. **R9'], ['1. **R4', '2. **R14', '3. **R9'], $head);

        return str_replace('- **R18:', '- ' . $item . $suffix . "\n- **R18:", $head);
    }
}
