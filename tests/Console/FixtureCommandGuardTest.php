<?php

declare(strict_types=1);

namespace App\Tests\Console;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * `doctrine:fixtures:load` must abort on any database whose name does not end
 * with `_demo`, and it must abort before the purge step.
 */
final class FixtureCommandGuardTest extends KernelTestCase
{
    public function testFixturesLoadIsRefusedOnANonDemoDatabase(): void
    {
        self::bootKernel();

        $connection = self::$kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', $connection->getDatabase(), 'this test needs the test database');

        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        $exitCode = $tester->run(['command' => 'doctrine:fixtures:load', '--no-interaction' => true]);
        $display = $tester->getDisplay();

        self::assertNotSame(0, $exitCode, 'the fixtures load must fail on a non-demo database');
        self::assertStringContainsString('_demo', $display);
        self::assertStringContainsString($connection->getDatabase(), $display);
    }
}
