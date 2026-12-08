<?php

declare(strict_types=1);

namespace App\Tests\IoT;

use App\Entity\Machine;
use App\Entity\MachineCommandAudit;
use App\Entity\MachineStatus;
use App\Entity\User;
use App\Service\IoT\MachineCommandService;
use App\Service\Machine\MachineControlDispatcher;
use App\Service\Machine\MachineConnectivityService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Saving a control must dispatch the command that control implies — or report
 * that nothing was sent.
 *
 * The regression this locks down: saving ONLY targetTemperatureC while the
 * heater was off produced an empty plan. The API still answered 200 (with
 * `dispatch.state = unchanged`), nothing was audited, nothing was published,
 * and the operator had no way to see that the setpoint never left the server.
 */
final class MachineControlDispatcherTest extends KernelTestCase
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

    public function testSavedTargetTemperatureIsDispatchedWhileTheHeaterIsOff(): void
    {
        $machine = $this->createOnlineMachine('heater-off');
        self::assertFalse($machine->isHeaterEnabled(), 'baseline: the heater is off');

        $machine->setTargetTemperatureC(60);
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, ['targetTemperatureC' => 60]);

        self::assertSame(MachineControlDispatcher::STATE_SENT, $dispatch['state'], 'a saved setpoint is a real command, not a no-op');
        self::assertSame(['setTargetTemperature'], array_column($dispatch['commands'], 'command'));
        self::assertSame(60.0, $dispatch['commands'][0]['value']);
        self::assertNotNull($dispatch['commands'][0]['commandId'], 'the command is correlated like any other dispatch');
        self::assertSame('sent', $dispatch['commands'][0]['state']);

        $audits = $this->auditsFor($machine);
        self::assertCount(1, $audits, 'the dispatch is audited, so the command is traceable');
        self::assertSame('setTargetTemperature', $audits[0]->getCommand()->value);
        self::assertSame(60.0, $audits[0]->getValue());
    }

    public function testSavingTheSetpointDoesNotStartHeating(): void
    {
        $machine = $this->createOnlineMachine('idle-setpoint');

        $machine->setTargetTemperatureC(245);
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, ['targetTemperatureC' => 245]);

        self::assertSame(
            ['setTargetTemperature'],
            array_column($dispatch['commands'], 'command'),
            'heater off: the setpoint is stored, `start` is never implied',
        );
    }

    public function testHeatingMachineTakesTheNewSetpointWithoutRestarting(): void
    {
        $machine = $this->createOnlineMachine('heating');

        $machine->setHeaterEnabled(true)->setStatus(MachineStatus::Heating)->setTargetTemperatureC(200);
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, ['targetTemperatureC' => 200]);

        self::assertSame(MachineControlDispatcher::STATE_SENT, $dispatch['state']);
        self::assertSame(
            ['setTargetTemperature'],
            array_column($dispatch['commands'], 'command'),
            'start only enters HEATING from idle/error',
        );
    }

    public function testRealNoOpIsReportedAsUnchangedAndPublishesNothing(): void
    {
        $machine = $this->createOnlineMachine('idle-off');

        $dispatch = $this->dispatcher->dispatch($machine, ['heaterOn' => false]);

        self::assertSame(MachineControlDispatcher::STATE_UNCHANGED, $dispatch['state']);
        self::assertSame([], $dispatch['commands'], 'the UI must be able to say "no command sent"');
        self::assertSame([], $this->auditsFor($machine), 'a no-op writes no audit row');
    }

    public function testOfflineMachineSendsNothing(): void
    {
        $machine = $this->createMachine('offline');

        $machine->setTargetTemperatureC(60);
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, ['targetTemperatureC' => 60]);

        self::assertSame(MachineControlDispatcher::STATE_OFFLINE, $dispatch['state']);
        self::assertSame([], $this->auditsFor($machine));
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
        $machine = $this->createMachine($suffix);
        $machine->setStatus(MachineStatus::Idle)->markAsSeen();
        $this->em->flush();

        return $machine;
    }

    private function createMachine(string $suffix): Machine
    {
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $user = new User();
        $user->setEmail(sprintf('control-dispatcher-%s@3awedlou.test', $suffix))
            ->setName('Control Dispatcher');
        $user->setPassword($hasher->hashPassword($user, 'secret-password'));
        $this->em->persist($user);

        $machine = new Machine();
        $machine->setName('Control Unit')
            ->setIdentifier(sprintf('control-%s-%s', $suffix, substr(Uuid::v7()->toBase32(), 0, 6)))
            ->setStatus(MachineStatus::Offline)
            ->setOwner($user);
        $this->em->persist($machine);
        $this->em->flush();

        return $machine;
    }
}
