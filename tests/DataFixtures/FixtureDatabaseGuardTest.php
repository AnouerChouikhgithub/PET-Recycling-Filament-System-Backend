<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures;

use App\DataFixtures\AppFixtures;
use PHPUnit\Framework\TestCase;

/**
 * The demo fixtures must never be able to wipe the real machine database.
 */
final class FixtureDatabaseGuardTest extends TestCase
{
    public function testDemoDatabaseIsAllowed(): void
    {
        AppFixtures::assertFixtureDatabase('db_3awedlou_demo');

        /* The call above IS the assertion: it returns silently for a *_demo
         * database.  `assertTrue(true, ...)` was always true and PHPStan
         * rejected it; addToAssertionCount keeps the test out of "risky". */
        $this->addToAssertionCount(1);
    }

    public function testRealDatabasesAreRefused(): void
    {
        $refused = ['db_3awedlou', 'db_3awedlou_test', '3awedlou', '', 'db_demo_3awedlou'];

        foreach ($refused as $database) {
            try {
                AppFixtures::assertFixtureDatabase($database);
                self::fail(sprintf('database "%s" must be refused', $database));
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('_demo', $exception->getMessage());
                self::assertStringContainsString($database, $exception->getMessage());
            }
        }
    }
}
