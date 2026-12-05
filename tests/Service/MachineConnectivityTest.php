<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Machine;
use App\Entity\MachineStatus;
use App\Service\Machine\MachineConnectivityService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The derived-offline window.
 *
 * The bench reports telemetry every 2 s, so the threshold is 1 minute: long
 * enough to survive one Wi-Fi/MQTT retry, short enough that a dead gateway
 * stops looking alive. This pins both the configured value and the boundary
 * rule (`>` not `>=`: exactly 60 s is still online).
 */
final class MachineConnectivityTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    private MachineConnectivityService $connectivity;

    protected function setUp(): void
    {
        static::bootKernel();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em = $em;

        /** @var MachineConnectivityService $connectivity */
        $connectivity = static::getContainer()->get(MachineConnectivityService::class);
        $this->connectivity = $connectivity;
    }

    public function testConfiguredThresholdIsSixtySeconds(): void
    {
        self::assertFalse(
            $this->connectivity->isOffline($this->machineLastSeenSecondsAgo(30)),
            '30 s of silence (15 missed 2 s samples) is still online',
        );

        self::assertTrue(
            $this->connectivity->isOffline($this->machineLastSeenSecondsAgo(90)),
            '90 s of silence must be offline',
        );
    }

    public function testExactlySixtySecondsIsStillOnline(): void
    {
        // Compare against the STORED timestamp and an explicit "now": the
        // boundary must not depend on how long the test takes to run.
        $machine = $this->machineLastSeenSecondsAgo(0);
        $lastSeen = $machine->getLastSeenAt();
        self::assertInstanceOf(\DateTimeImmutable::class, $lastSeen);

        self::assertFalse(
            $this->connectivity->isOffline($machine, $lastSeen->modify('+60 seconds')),
            'the rule is "older than", so exactly 60 s stays online',
        );

        self::assertTrue(
            $this->connectivity->isOffline($machine, $lastSeen->modify('+61 seconds')),
            'one second past the window flips to offline',
        );
    }

    public function testSecondsSinceLastSeenMatchesTheStoredTimestamp(): void
    {
        $machine = $this->machineLastSeenSecondsAgo(45);
        $seconds = $this->connectivity->secondsSinceLastSeen($machine);

        self::assertNotNull($seconds);
        self::assertGreaterThanOrEqual(44, $seconds);
        self::assertLessThanOrEqual(47, $seconds);
    }

    /**
     * Creates a machine whose last_seen_at is `$seconds` in the past, then
     * reloads it: last_seen_at is written by targeted SQL, never by a setter.
     */
    private function machineLastSeenSecondsAgo(int $seconds): Machine
    {
        $machine = new Machine();
        $machine->setName('Connectivity Unit')
            ->setIdentifier(sprintf('conn-%s', Uuid::v7()->toBase32()))
            ->setStatus(MachineStatus::Idle);
        $this->em->persist($machine);
        $this->em->flush();

        $this->em->getConnection()->executeStatement(
            'UPDATE machine SET last_seen_at = now() - make_interval(secs => :seconds) WHERE id = :id',
            ['seconds' => $seconds, 'id' => $machine->getId()->toRfc4122()],
        );

        $this->em->clear();

        $reloaded = $this->em->find(Machine::class, $machine->getId());
        if (!$reloaded instanceof Machine) {
            throw new \LogicException('Machine disappeared from the database.');
        }

        return $reloaded;
    }
}
