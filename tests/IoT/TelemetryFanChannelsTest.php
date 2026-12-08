<?php

declare(strict_types=1);

namespace App\Tests\IoT;

use App\Entity\Machine;
use App\Entity\MachineTelemetry;
use App\Dto\Transformer\MachineViewFactory;
use App\Repository\MachineTelemetryRepository;
use App\Service\IoT\TelemetryProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The v2 per-fan telemetry channels (shared contract):
 *
 *   fanSpeedA / fanSpeedB  — APPLIED duty per fan, percent 0-100;
 *   fanSpeed               — kept, and equals max(A, B);
 *   absent                 — NULL ("not reported"), never 0;
 *   out of range           — rejected, never clamped.
 *
 * The same processor runs for HTTP ingest and the MQTT consumer, so these
 * rules hold on both paths.
 */
final class TelemetryFanChannelsTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    private TelemetryProcessor $processor;

    private MachineTelemetryRepository $telemetry;

    private MachineViewFactory $views;

    protected function setUp(): void
    {
        static::bootKernel();

        $container = static::getContainer();

        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        $this->em = $em;

        /** @var TelemetryProcessor $processor */
        $processor = $container->get(TelemetryProcessor::class);
        $this->processor = $processor;

        /** @var MachineTelemetryRepository $telemetry */
        $telemetry = $container->get(MachineTelemetryRepository::class);
        $this->telemetry = $telemetry;

        /** @var MachineViewFactory $views */
        $views = $container->get(MachineViewFactory::class);
        $this->views = $views;
    }

    public function testPerFanDutiesAreStoredAndFanSpeedIsTheHighestOfThem(): void
    {
        $machine = $this->createMachine('fan-ab');

        $sample = $this->processor->process($machine, [
            'temperature' => 190.0,
            'fanSpeedA' => 30,
            'fanSpeedB' => 70,
        ]);

        self::assertSame(30, $sample->getFanSpeedA());
        self::assertSame(70, $sample->getFanSpeedB());
        self::assertSame(70, $sample->getFanSpeed(), 'fanSpeed stays the linked value: max(A, B)');
    }

    public function testASingleReportedFanStillSetsFanSpeed(): void
    {
        $machine = $this->createMachine('fan-a-only');

        $sample = $this->processor->process($machine, [
            'temperature' => 190.0,
            'fanSpeedA' => 55,
        ]);

        self::assertSame(55, $sample->getFanSpeedA());
        self::assertNull($sample->getFanSpeedB(), 'unreported B is not 0');
        self::assertSame(55, $sample->getFanSpeed());
    }

    public function testMissingFanChannelsStayNull(): void
    {
        $machine = $this->createMachine('fan-missing');

        $sample = $this->processor->process($machine, ['temperature' => 190.0]);

        self::assertNull($sample->getFanSpeedA(), '"not reported" is never stored as 0');
        self::assertNull($sample->getFanSpeedB());
        self::assertNull($sample->getFanSpeed());
    }

    public function testOutOfRangePerFanDutyIsRejectedNotClamped(): void
    {
        $machine = $this->createMachine('fan-range');

        try {
            $this->processor->process($machine, ['temperature' => 190.0, 'fanSpeedA' => 101]);
            self::fail('a fan duty above 100 % must be rejected');
        } catch (\App\Api\Exception\ValidationException $exception) {
            self::assertArrayHasKey('fanSpeedA', $exception->violations);
        }

        try {
            $this->processor->process($machine, ['temperature' => 190.0, 'fanSpeedB' => -1]);
            self::fail('a negative fan duty must be rejected');
        } catch (\App\Api\Exception\ValidationException $exception) {
            self::assertArrayHasKey('fanSpeedB', $exception->violations);
        }
    }

    public function testANonIntegerPerFanDutyIsATypeError(): void
    {
        $machine = $this->createMachine('fan-type');

        $this->expectException(\App\Api\Exception\ValidationException::class);

        $this->processor->process($machine, ['temperature' => 190.0, 'fanSpeedA' => 30.5]);
    }

    public function testTelemetryHistoryAndDetailExposeBothFanChannels(): void
    {
        $machine = $this->createMachine('fan-history');

        $this->processor->process($machine, [
            'temperature' => 190.0,
            'fanSpeedA' => 20,
            'fanSpeedB' => 80,
            'recordedAt' => '2026-01-01T00:00:00+00:00',
        ]);

        $rows = $this->telemetry->findHistoryRows($machine, 10);
        self::assertCount(1, $rows);

        $row = $this->views->telemetryRow($rows[0]);
        self::assertSame(20, $row['fanSpeedA']);
        self::assertSame(80, $row['fanSpeedB']);

        $latest = $this->telemetry->findLatest($machine);
        self::assertInstanceOf(MachineTelemetry::class, $latest);
        $detail = $this->views->telemetry($latest);
        self::assertSame(20, $detail['fanSpeedA']);
        self::assertSame(80, $detail['fanSpeedB']);
    }

    private function createMachine(string $suffix): Machine
    {
        $machine = new Machine();
        $machine->setName('Fan Channels Unit')
            ->setIdentifier(sprintf('fan-%s-%s', $suffix, substr(Uuid::v7()->toBase32(), 0, 6)));
        $this->em->persist($machine);
        $this->em->flush();

        return $machine;
    }
}
