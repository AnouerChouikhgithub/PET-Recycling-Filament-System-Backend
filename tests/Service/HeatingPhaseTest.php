<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Machine;
use App\Entity\MachineStatus;
use App\Entity\MachineTelemetry;
use App\Service\Machine\HeatingPhaseResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Heating phase derived from telemetry only:
 * off / heating_up / holding (2 °C for 30 s) / cooling / fault.
 */
final class HeatingPhaseTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    private HeatingPhaseResolver $resolver;

    protected function setUp(): void
    {
        static::bootKernel();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em = $em;

        /** @var HeatingPhaseResolver $resolver */
        $resolver = static::getContainer()->get(HeatingPhaseResolver::class);
        $this->resolver = $resolver;
    }

    public function testNoTelemetryIsOff(): void
    {
        $machine = $this->createMachine();

        $phase = $this->resolver->resolve($machine);

        self::assertSame('off', $phase['phase']);
        self::assertNull($phase['temperatureC']);
        self::assertNull($phase['holdingSince']);
    }

    public function testALatchedFaultIsFault(): void
    {
        $machine = $this->createMachine();
        $this->sample($machine, 240.0, 245.0, true, faultCode: 4);

        self::assertSame('fault', $this->resolver->resolve($machine)['phase']);
    }

    public function testABarrelBelowTheTargetWithTheHeaterOnIsHeatingUp(): void
    {
        $machine = $this->createMachine();
        $this->sample($machine, 150.0, 200.0, true);

        self::assertSame('heating_up', $this->resolver->resolve($machine)['phase']);
    }

    public function testThirtySecondsInsideTheBandIsHolding(): void
    {
        $machine = $this->createMachine();
        $start = new \DateTimeImmutable('-32 seconds');

        for ($i = 0; $i <= 8; ++$i) {
            $this->sample($machine, 199.5, 200.0, true, at: $start->add(new \DateInterval(sprintf('PT%dS', $i * 4))));
        }

        $phase = $this->resolver->resolve($machine);

        self::assertSame('holding', $phase['phase']);
        self::assertNotNull($phase['holdingSince'], 'the start of the in-band run is reported');
    }

    public function testAShortRunInsideTheBandIsNotHoldingYet(): void
    {
        $machine = $this->createMachine();
        $start = new \DateTimeImmutable('-12 seconds');

        for ($i = 0; $i <= 3; ++$i) {
            $this->sample($machine, 199.5, 200.0, true, at: $start->add(new \DateInterval(sprintf('PT%dS', $i * 4))));
        }

        self::assertSame('heating_up', $this->resolver->resolve($machine)['phase'], '12 s is not 30 s');
    }

    public function testAFallingBarrelAfterAStopIsCooling(): void
    {
        $machine = $this->createMachine();
        $this->sample($machine, 245.0, 245.0, false, at: new \DateTimeImmutable('-10 seconds'));
        $this->sample($machine, 240.0, 245.0, false, at: new \DateTimeImmutable('-5 seconds'));

        self::assertSame('cooling', $this->resolver->resolve($machine)['phase']);
    }

    public function testAnIdleMachineWellBelowTheTargetIsOff(): void
    {
        $machine = $this->createMachine();
        $this->sample($machine, 21.0, 200.0, false);

        self::assertSame('off', $this->resolver->resolve($machine)['phase']);
    }

    private function createMachine(): Machine
    {
        $machine = new Machine();
        $machine->setName('Phase Unit')
            ->setIdentifier('phase-'.substr(Uuid::v7()->toBase32(), 0, 12))
            ->setStatus(MachineStatus::Idle)
            ->markAsSeen();
        $this->em->persist($machine);
        $this->em->flush();

        return $machine;
    }

    private function sample(
        Machine $machine,
        float $temperature,
        float $target,
        bool $heater,
        ?int $faultCode = null,
        ?\DateTimeImmutable $at = null,
    ): void {
        $telemetry = new MachineTelemetry();
        $telemetry->setMachine($machine)
            ->setTemperature($temperature)
            ->setTargetTemperature($target)
            ->setHeaterState($heater)
            ->setFaultCode($faultCode)
            ->setRecordedAt($at ?? new \DateTimeImmutable());

        $this->em->persist($telemetry);
        $this->em->flush();
    }
}
