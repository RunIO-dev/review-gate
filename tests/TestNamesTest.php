<?php

declare(strict_types=1);

namespace Runio\Review\Tests;

use PHPUnit\Framework\TestCase;
use Runio\Review\TestNames;

final class TestNamesTest extends TestCase
{
    public function testTheTestsOfAPhpFile(): void
    {
        $names = TestNames::ofPhp(<<<'PHP'
            <?php
            namespace Acme\Ui\Tests;

            use PHPUnit\Framework\Attributes\Test;

            final class GuardTest extends \PHPUnit\Framework\TestCase
            {
                public function testALocalRequestComesIn(): void {}

                #[Test]
                public function a_request_from_outside_stays_out(): void {}

                #[\PHPUnit\Framework\Attributes\Test]
                public function another(): void {}

                /** @test */
                public function oldStyle(): void {}

                public function helper(): void {}
                private function testNotPublic(): void {}
                public static function provider(): array { return []; }
            }
            PHP);

        self::assertSame(['a_request_from_outside_stays_out', 'another', 'oldStyle', 'testALocalRequestComesIn'], $names);
    }

    public function testAPhpFileThatCannotBeReadHasNoTests(): void
    {
        self::assertSame([], TestNames::ofPhp('<?php class {'));
    }

    public function testTheTestsOfABrowserScript(): void
    {
        $names = TestNames::ofScript(<<<'JS'
            import { test, expect } from '@playwright/test';

            test.describe('the export', () => {
                test('a task that fails shows an error', async ({ page }) => {});
                test("it's stopped by its button", async ({ page }) => {});
                test(`a title in backticks`, async () => {});
                test.skip('left out for now', async () => {});
            });
            // test('in a comment', () => {});
            it('counts for vitest too', () => {});
            JS);

        self::assertSame(
            ['a task that fails shows an error', 'a title in backticks', 'counts for vitest too', "it's stopped by its button", 'left out for now'],
            $names,
        );
    }
}
