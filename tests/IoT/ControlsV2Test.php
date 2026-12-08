<?php

declare(strict_types=1);

namespace App\Tests\IoT;

use App\Api\Exception\ValidationException;
use App\Entity\Machine;
use App\Entity\MachineCommandAudit;
use App\Entity\MachineCommandType;
use App\Entity\MachineStatus;
use App\Entity\User;
use App\Service\IoT\MachineCommandGuard;
use App\Service\IoT\MachineCommandService;
use App\Service\Machine\MachineControlDispatcher;
use App\Service\Machine\MachineControlService;
use App\Service\Machine\MachineConnectivityService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The v2 fan contract, end to end inside the backend:
 *
 *   - guard: setFanA / setFanB use exactly the same 0-100 % fan range as setFan;
 *   - dispatcher: fanLinked true -> one setFan, false -> setFanA + setFanB;
 *   - a target temperature alone never sends `start`;
 *   - a speed change never resumes a paused session;
 *   - heaterOn true with no saved target is refused with a clear error.
 */
final class ControlsV2Test extends KernelTestCase
{
    private EntityManagerInterface $em;

    private MachineControlDispatcher $dispatcher;

    protected function setUp(): void
    {
        static::bootKernel();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em = $em;

        /** @var MachineCommandService $commands */
        $commands = static::getContainer()->get(MachineCommandService::class);
        /** @var MachineConnectivityService $connectivity */
        $connectivity = static::getContainer()->get(MachineConnectivityService::class);

        $this->dispatcher = new MachineControlDispatcher($commands, $connectivity);
    }

    public function testGuardAcceptsBothNewFanCommandsInTheExistingFanRange(): void
    {
        /** @var MachineCommandGuard $guard */
        $guard = static::getContainer()->get(MachineCommandGuard::class);
        $machine = $this->createOnlineMachine('guard-fan');

        foreach ([MachineCommandType::SetFanA, MachineCommandType::SetFanB] as $type) {
            self::assertSame(0.0, (float) $guard->guard($machine, $type, ['command' => $type->value, 'value' => 0]));
            self::assertSame(100.0, (float) $guard->guard($machine, $type, ['command' => $type->value, 'value' => 100]));
        }

        $this->expectException(ValidationException::class);

        try {
            $guard->guard($machine, MachineCommandType::SetFanA, ['command' => 'setFanA', 'value' => 101]);
        } finally {
            self::assertSame(
                MachineCommandType::SetFanA,
                MachineCommandType::from('setFanA'),
                'setFanA is a real command type',
            );
        }
    }

    public function testLinkedFansSendOneSetFanCommand(): void
    {
        $machine = $this->createOnlineMachine('fan-linked');
        self::assertTrue($machine->isFanLinked(), 'the default is linked');

        $machine->setFanEnabled(true)->setFanPercent(40);
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, ['fanPercent' => 40]);

        self::assertSame(['setFan'], array_column($dispatch['commands'], 'command'));
        self::assertSame(40.0, $dispatch['commands'][0]['value']);
        self::assertSame('sent', $dispatch['state']);
    }

    public function testUnlinkedFansSendFanAAndFanB(): void
    {
        $machine = $this->createOnlineMachine('fan-unlinked');

        $machine->setFanLinked(false)->setFanEnabled(true)->setFanPercent(40);
        $machine->setFanAPercent(30)->setFanBPercent(70);
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, [
            'fanLinked' => false,
            'fanAPercent' => 30,
            'fanBPercent' => 70,
        ]);

        self::assertSame(['setFanA', 'setFanB'], array_column($dispatch['commands'], 'command'));
        self::assertSame(30.0, $dispatch['commands'][0]['value']);
        self::assertSame(70.0, $dispatch['commands'][1]['value']);
        self::assertSame('sent', $dispatch['state']);
    }

    public function testSwitchingBackToLinkedSendsOneSetFan(): void
    {
        $machine = $this->createOnlineMachine('fan-relinked');

        $machine->setFanLinked(true)->setFanEnabled(true)->setFanPercent(55);
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, ['fanLinked' => true]);

        self::assertSame(['setFan'], array_column($dispatch['commands'], 'command'));
        self::assertSame(55.0, $dispatch['commands'][0]['value']);
    }

    public function testTargetTemperatureAloneNeverStartsHeating(): void
    {
        $machine = $this->createOnlineMachine('target-no-start');

        // Heater ON already, machine idle: an earlier build added `start` here.
        $machine->setHeaterEnabled(true)->setTargetTemperatureC(230);
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, ['targetTemperatureC' => 230]);

        self::assertSame(
            ['setTargetTemperature'],
            array_column($dispatch['commands'], 'command'),
            'a target is a setpoint, never a start',
        );
    }

    public function testHeaterOnSendsTheSetpointThenStart(): void
    {
        $machine = $this->createOnlineMachine('heater-on');

        $machine->setHeaterEnabled(true)->setTargetTemperatureC(245);
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, ['heaterOn' => true]);

        self::assertSame(['setTargetTemperature', 'start'], array_column($dispatch['commands'], 'command'));
    }

    public function testSpeedChangeDoesNotResumeAPausedSession(): void
    {
        $machine = $this->createOnlineMachine('speed-no-resume');

        // The service saves the intent first, then dispatches (same order here).
        $machine->setMotorEnabled(true)->setMotorSpeed(60)->setStatus(MachineStatus::Paused);
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, ['motorSpeed' => 60]);

        self::assertSame(['setMotorSpeed'], array_column($dispatch['commands'], 'command'), 'a speed is not a resume');
        self::assertSame(60.0, $dispatch['commands'][0]['value']);
    }

    public function testHeaterOnWithoutSavedTargetIsRefused(): void
    {
        $machine = $this->createOnlineMachine('heater-no-target');
        self::assertNull($machine->getTargetTemperatureC());

        /** @var MachineControlService $controls */
        $controls = static::getContainer()->get(MachineControlService::class);

        try {
            $controls->update($machine, ['heaterOn' => true]);
            self::fail('the heater must not start without a saved target');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('heaterOn', $exception->violations);
            self::assertStringContainsString('target temperature', implode(' ', $exception->violations['heaterOn']));
        }

        self::assertNotSame(MachineStatus::Heating, $machine->getStatus(), 'a refused start changes no state');
        self::assertSame([], $this->auditsFor($machine), 'a refused start publishes and audits nothing');
    }

    public function testControlsViewCarriesFanLinkageAndThePerFanValues(): void
    {
        $machine = $this->createOnlineMachine('view-fans');

        $machine->setFanLinked(false)->setFanEnabled(true)->setFanAPercent(20)->setFanBPercent(80);
        $this->em->flush();

        /** @var MachineControlService $controls */
        $controls = static::getContainer()->get(MachineControlService::class);
        $view = $controls->view($machine);

        self::assertFalse($view['fanLinked']);
        self::assertSame(20, $view['fanAPercent']);
        self::assertSame(80, $view['fanBPercent']);
        self::assertArrayHasKey('fanAPercent', $view['applied']);
        self::assertArrayHasKey('fanBPercent', $view['applied']);
        self::assertNull($view['applied']['fanAPercent'], 'no telemetry yet: not reported, not 0');
    }

    /** @return list<MachineCommandAudit> */
    private function auditsFor(Machine $machine): array
    {
        /** @var list<MachineCommandAudit> $rows */
        $rows = $this->em->getRepository(MachineCommandAudit::class)->findBy(['machine' => $machine]);

        return $rows;
    }

    private function createOnlineMachine(string $suffix): Machine
    {
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $user = new User();
        $user->setEmail(sprintf('controls-v2-%s-%s@3awedlou.test', $suffix, substr(Uuid::v7()->toBase32(), 0, 6)))
            ->setName('Controls V2');
        $user->setPassword($hasher->hashPassword($user, 'secret-password'));
        $this->em->persist($user);

        $machine = new Machine();
        $machine->setName('Controls V2 Unit')
            ->setIdentifier(sprintf('controls-v2-%s-%s', $suffix, substr(Uuid::v7()->toBase32(), 0, 6)))
            ->setStatus(MachineStatus::Idle)
            ->setOwner($user)
            ->markAsSeen();
        $this->em->persist($machine);
        $this->em->flush();

        return $machine;
    }
}
