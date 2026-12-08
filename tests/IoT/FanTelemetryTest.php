<?php

declare(strict_types=1);

namespace App\Tests\IoT;

use App\Api\Exception\ValidationException;
use App\Entity\Machine;
use App\Entity\MachineStatus;
use App\Entity\MachineTelemetry;
use App\Entity\User;
use App\Service\IoT\TelemetryProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The per-fan telemetry channels (v2 contract):
 *
 *   - fanSpeedA / fanSpeedB are stored as reported, NULL stays "not reported";
 *   - fanSpeed keeps its meaning and equals max(A, B);
 *   - an out-of-range duty is rejected, never clamped.
 */
final class FanTelemetryTest extends KernelTestCase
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

    public function testBothFanSpeedsAreStoredAndFanSpeedIsTheHigherOne(): void
    {
        $machine = $this->createMachine('fan-both');

        $telemetry = $this->processor->process($machine, [
            'fanState' => true,
            'fanSpeedA' => 20,
            'fanSpeedB' => 80,
        ]);

        self::assertSame(20, $telemetry->getFanSpeedA());
        self::assertSame(80, $telemetry->getFanSpeedB());
        self::assertSame(80, $telemetry->getFanSpeed(), 'fanSpeed = max(A, B)');
    }

    public function testASingleReportedFanLeavesTheOtherChannelNull(): void
    {
        $machine = $this->createMachine('fan-one');

        $telemetry = $this->processor->process($machine, ['fanSpeedA' => 40]);

        self::assertSame(40, $telemetry->getFanSpeedA());
        self::assertNull($telemetry->getFanSpeedB(), 'not reported is never 0');
        self::assertSame(40, $telemetry->getFanSpeed());
    }

    public function testAnOutOfRangeFanSpeedIsRejected(): void
    {
        $machine = $this->createMachine('fan-bad');

        $this->expectException(ValidationException::class);

        $this->processor->process($machine, ['fanSpeedB' => 120]);
    }

    public function testTheTelemetryViewExposesBothChannels(): void
    {
        $machine = $this->createMachine('fan-view');

        $telemetry = $this->processor->process($machine, ['fanSpeedA' => 15, 'fanSpeedB' => 15]);
        $view = $this->processor->telemetryView($telemetry);

        self::assertSame(15, $view['fanSpeedA']);
        self::assertSame(15, $view['fanSpeedB']);
        self::assertSame(15, $view['fanSpeed']);
    }

    private function createMachine(string $suffix): Machine
    {
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $user = new User();
        $user->setEmail(sprintf('fan-telemetry-%s-%s@3awedlou.test', $suffix, substr(Uuid::v7()->toBase32(), 0, 6)))
            ->setName('Fan Telemetry');
        $user->setPassword($hasher->hashPassword($user, 'secret-password'));
        $this->em->persist($user);

        $machine = new Machine();
        $machine->setName('Fan Telemetry Unit')
            ->setIdentifier(sprintf('fan-telemetry-%s-%s', $suffix, substr(Uuid::v7()->toBase32(), 0, 6)))
            ->setStatus(MachineStatus::Idle)
            ->setOwner($user)
            ->markAsSeen();
        $this->em->persist($machine);
        $this->em->flush();

        return $machine;
    }
}
