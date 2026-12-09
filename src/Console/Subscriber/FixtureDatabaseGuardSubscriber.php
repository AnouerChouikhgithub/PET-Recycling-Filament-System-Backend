<?php

declare(strict_types=1);

namespace App\Console\Subscriber;

use App\DataFixtures\AppFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Stops `doctrine:fixtures:load` BEFORE it purges anything, unless the app is
 * connected to a demo database (name ends with `_demo`).
 *
 * The check inside AppFixtures::load() runs too late by itself: the fixtures
 * command purges the database first, then calls load(). A wrong database would
 * already be empty by then.
 */
final class FixtureDatabaseGuardSubscriber implements EventSubscriberInterface
{
    private const GUARDED_COMMAND = 'doctrine:fixtures:load';

    public function __construct(private readonly Connection $connection)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::COMMAND => 'onConsoleCommand'];
    }

    public function onConsoleCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();

        if (null === $command || self::GUARDED_COMMAND !== $command->getName()) {
            return;
        }

        AppFixtures::assertFixtureDatabase($this->connection->getDatabase());
    }
}
