<?php

declare(strict_types=1);

namespace App\Tests\IoT;

use App\Entity\Machine;
use App\Entity\MachineCommandAudit;
use App\Entity\MachineStatus;
use App\Entity\User;
use App\Service\IoT\TelemetryProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Two telemetry-driven safety rules:
 *
 *   - the saved heaterOn intent is cleared when the machine reports idle, a
 *     fault code, or a report after the offline window (restart/reconnect);
 *   - an online, idle machine with fresh telemetry and a saved target that
 *     differs from the reported one gets `setTargetTemperature` ONLY, at most
 *     once per five minutes, audited like any other command.
 */
final class HeaterIntentAndReconcileTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    private TelemetryProcessor $processor;

    protected function setUp(): void
    {
        static::bootKernel();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em = $em;

        /** @var TelemetryProcessor $processor */
        $processor = static::getContainer()->get(TelemetryProcessor::class);
        $this->processor = $processor;
    }

    public function testAnIdleReportClearsTheSavedHeaterOnIntent(): void
    {
        $machine = $this->createMachine('idle');
        $machine->setHeaterEnabled(true);
        $this->em->flush();

        $this->processor->process($machine, ['temperature' => 21.0, 'status' => 'idle']);

        self::assertFalse($this->reload($machine)->isHeaterEnabled(), 'idle means the heater is not on');
    }

    public function testAFaultCodeClearsTheSavedHeaterOnIntent(): void
    {
        $machine = $this->createMachine('fault');
        $machine->setHeaterEnabled(true);
        $this->em->flush();

        $this->processor->process($machine, ['temperature' => 240.0, 'faultCode' => 4]);

        self::assertFalse($this->reload($machine)->isHeaterEnabled(), 'a latched fault clears the intent');
    }

    public function testAReportAfterTheOfflineWindowClearsTheSavedHeaterOnIntent(): void
    {
        $machine = $this->createMachine('restart');
        $machine->setHeaterEnabled(true);
        $machine->markAsSeen(new \DateTimeImmutable('-5 minutes'));
        $this->em->flush();

        $this->processor->process($machine, ['temperature' => 21.0]);

        self::assertFalse($this->reload($machine)->isHeaterEnabled(), 'a restart cannot keep a saved heater on');
    }

    public function testAnIdleMachineWithADifferentReportedTargetIsReconciled(): void
    {
        $machine = $this->createMachine('reconcile');
        $machine->setTargetTemperatureC(210);
        $this->em->flush();

        $this->processor->process($machine, [
            'temperature' => 150.0,
            'targetTemperature' => 200.0,
            'status' => 'idle',
        ]);

        $audits = $this->audits($machine);
        self::assertCount(1, $audits, 'one repair command');
        self::assertSame('setTargetTemperature', $audits[0]->getCommand()->value, 'a setpoint, never a start');
        self::assertSame(210.0, $audits[0]->getValue(), 'the saved target is re-sent');
    }

    public function testTheRepairIsSentAtMostOncePerFiveMinutes(): void
    {
        $machine = $this->createMachine('throttle');
        $machine->setTargetTemperatureC(210);
        $this->em->flush();

        $payload = ['temperature' => 150.0, 'targetTemperature' => 200.0, 'status' => 'idle'];
        $this->processor->process($machine, $payload);
        $this->processor->process($machine, $payload);

        self::assertCount(1, $this->audits($machine), 'the second sample is inside the 5 minute window');
    }

    public function testNothingIsSentWhileTheMachineIsHeating(): void
    {
        $machine = $this->createMachine('heating', MachineStatus::Heating);
        $machine->setTargetTemperatureC(210);
        $this->em->flush();

        $this->processor->process($machine, [
            'temperature' => 150.0,
            'targetTemperature' => 200.0,
            'status' => 'heating',
        ]);

        self::assertSame([], $this->audits($machine), 'a running process is never raced');
    }

    public function testNothingIsSentWhenTheReportedTargetAlreadyMatches(): void
    {
        $machine = $this->createMachine('match');
        $machine->setTargetTemperatureC(200);
        $this->em->flush();

        $this->processor->process($machine, [
            'temperature' => 199.0,
            'targetTemperature' => 200.0,
            'status' => 'idle',
        ]);

        self::assertSame([], $this->audits($machine));
    }

    private function createMachine(string $suffix, MachineStatus $status = MachineStatus::Idle): Machine
    {
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $user = new User();
        $user->setEmail(sprintf('heater-%s-%s@3awedlou.test', $suffix, substr(Uuid::v7()->toBase32(), 0, 6)))
            ->setName('Heater Intent');
        $user->setPassword($hasher->hashPassword($user, 'secret-password'));
        $this->em->persist($user);

        $machine = new Machine();
        $machine->setName('Heater Intent Unit')
            ->setIdentifier(sprintf('heater-%s-%s', $suffix, substr(Uuid::v7()->toBase32(), 0, 6)))
            ->setStatus($status)
            ->setOwner($user)
            ->markAsSeen();
        $this->em->persist($machine);
        $this->em->flush();

        return $machine;
    }

    private function reload(Machine $machine): Machine
    {
        $id = $machine->getId();
        $this->em->clear();

        $reloaded = $this->em->find(Machine::class, $id);
        if (!$reloaded instanceof Machine) {
            throw new \LogicException('Machine disappeared from the database.');
        }

        return $reloaded;
    }

    /** @return list<MachineCommandAudit> */
    private function audits(Machine $machine): array
    {
        $this->em->clear();

        /** @var list<MachineCommandAudit> $rows */
        $rows = $this->em->getRepository(MachineCommandAudit::class)->findBy(['machine' => $machine]);

        return $rows;
    }
}
