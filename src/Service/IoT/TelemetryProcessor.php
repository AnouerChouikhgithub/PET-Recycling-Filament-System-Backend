<?php

declare(strict_types=1);

namespace App\Service\IoT;

use App\Api\Exception\ValidationException;
use App\Entity\Machine;
use App\Entity\MachineStatus;
use App\Entity\MachineTelemetry;
use App\Service\Agent\FaultCodeTable;
use App\Service\Machine\MachineConnectivityService;
use App\Service\Machine\MachineTargetReconciler;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The SINGLE telemetry ingestion pipeline for the whole platform.
 *
 * Every telemetry sample — whether it arrives over HTTP with a device token
 * (POST /api/machines/{id}/telemetry) or later over MQTT — flows through here:
 *
 *     MQTT message / HTTP POST
 *        → TelemetryProcessor::process()
 *        → validation
 *        → MachineTelemetry entity → PostgreSQL
 *        → machine status + lastSeenAt refreshed (race-safe UPDATE)
 *        → TelemetryProcessedEvent (future realtime layer)
 *
 * Concurrency: liveness is refreshed through
 * MachineConnectivityService::markSeen() — a targeted UPDATE (not a
 * read-modify-write of the whole entity), so concurrent ingests from several
 * devices can never resurrect stale status data. Connectivity has exactly one
 * implementation, shared with the MQTT consumer.
 */
final class TelemetryProcessor
{
    public const EVENT_NAME = 'app.machine_telemetry_processed';

    private const TEMPERATURE_MIN = -10.0;
    private const TEMPERATURE_MAX = 400.0;

    private const DIAMETER_MIN = 0.5;
    private const DIAMETER_MAX = 4.0;

    /** Motor speed is a PERCENT setting, 0–100 (100 % = 2500 steps/s). */
    private const MOTOR_SPEED_MIN = 0;
    private const MOTOR_SPEED_MAX = 100;

    /** Mega FaultCode 0-6 (safety.h). 0 is a report; NULL is not reported. */
    private const FAULT_CODE_MIN = 0;
    private const FAULT_CODE_MAX = 6;

    /** How far in the future a device-reported recordedAt may be (clock skew). */
    private const RECORDED_AT_FUTURE_TOLERANCE = 'PT5M';

    /** Lifecycle states a device may report for itself (never `offline`). */
    private const REPORTABLE_STATUSES = [
        MachineStatus::Idle,
        MachineStatus::Heating,
        MachineStatus::Extruding,
        MachineStatus::Paused,
        MachineStatus::Error,
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
        private readonly MachineConnectivityService $connectivity,
        private readonly MachineTargetReconciler $reconciler,
    ) {
    }

    /**
     * Machines whose current run of invalid thermistor readings was already
     * logged. A faulted probe produces this notice on EVERY sample (one per
     * 2 s on the bench), which floods the log and hides everything else: the
     * first sample of an episode is logged, the repeats are not. A plausible
     * reading ends the episode, so a new fault is logged again later.
     *
     * @var array<string, true>
     */
    private array $sensorFaultLogged = [];

    /**
     * Validate + persist one sample and refresh the machine's liveness state.
     *
     * @param array<string,mixed> $payload  raw fields (any subset of the
     *                                      MachineTelemetry channels + `extra` + `status`)
     * @param bool                $markSeen whether to bump lastSeenAt (true for
     *                                      real device reports; fixtures may pass false)
     *
     * @throws ValidationException when no channel is present or values are out of range
     */
    public function process(Machine $machine, array $payload, bool $markSeen = true): MachineTelemetry
    {
        $payload = $this->normalizeSensorFault($machine, $payload);

        $status = null;
        if (\array_key_exists('status', $payload)) {
            if (null !== $payload['status'] && !\is_string($payload['status'])) {
                throw $this->typeViolation('status', 'string');
            }
            $status = $payload['status'];
            unset($payload['status']);
        }

        $telemetry = $this->hydrate($machine, $payload);
        $violations = $this->validate($telemetry);
        if ([] !== $violations) {
            throw new ValidationException('Telemetry payload is invalid.', $violations);
        }

        $reported = null;
        if (null !== $status) {
            // Devices report their own lifecycle state; `offline` is derived by
            // the backend from lastSeenAt and is never accepted from a device.
            $reported = MachineStatus::tryFrom($status);
            if (null === $reported || !\in_array($reported, self::REPORTABLE_STATUSES, true)) {
                throw new ValidationException('Telemetry payload is invalid.', [
                    'status' => ['Accepted values: '.implode(', ', array_map(static fn (MachineStatus $s) => $s->value, self::REPORTABLE_STATUSES)).'.'],
                ]);
            }
        }

        $clearHeaterIntent = $this->shouldClearHeaterIntent($machine, $telemetry, $reported, $markSeen);

        $this->em->wrapInTransaction(function () use ($machine, $telemetry, $reported, $markSeen, $clearHeaterIntent): void {
            $this->em->persist($telemetry);
            $this->em->flush();

            if ($clearHeaterIntent && $machine->isHeaterEnabled()) {
                // The machine says it is idle, faulted or fresh after a
                // restart: keep the saved intent honest instead of claiming
                // the heater is on when it is not.
                $machine->setHeaterEnabled(false);
                $this->em->flush();
            }

            if ($markSeen) {
                // Race-safe targeted UPDATE — shared with the MQTT consumer
                // through MachineConnectivityService, the single source of
                // truth for connectivity. lastSeenAt only moves forward.
                $this->connectivity->markSeen($machine, $reported);
            }
        });

        $view = $this->telemetryView($telemetry);
        $this->dispatcher->dispatch(new TelemetryProcessedEvent($machine, $telemetry, $view), self::EVENT_NAME);
        $this->logger->info('Telemetry ingested.', [
            'machine' => $machine->getIdentifier(),
            'telemetryId' => $telemetry->getId()->toRfc4122(),
        ]);

        if ($markSeen) {
            $this->reconcileTarget($machine);
        }

        return $telemetry;
    }

    /**
     * JSON view of a sample — identical to MachineViewFactory::telemetry() so
     * HTTP ingestion and the future MQTT path expose the same shape.
     *
     * @return array<string, mixed>
     */
    public function telemetryView(MachineTelemetry $t): array
    {
        return [
            'id' => $t->getId()->toRfc4122(),
            'machineId' => $t->getMachine()->getId()->toRfc4122(),
            'temperature' => $t->getTemperature(),
            'targetTemperature' => $t->getTargetTemperature(),
            'heaterState' => $t->getHeaterState(),
            'motorState' => $t->getMotorState(),
            'motorSpeed' => $t->getMotorSpeed(),
            'fanState' => $t->getFanState(),
            'fanSpeed' => $t->getFanSpeed(),
            'fanSpeedA' => $t->getFanSpeedA(),
            'fanSpeedB' => $t->getFanSpeedB(),
            'faultCode' => $t->getFaultCode(),
            'fault' => FaultCodeTable::describe($t->getFaultCode()),
            'filamentSpeed' => $t->getFilamentSpeed(),
            'filamentDiameter' => $t->getFilamentDiameter(),
            'energyConsumption' => $t->getEnergyConsumption(),
            'extra' => $t->getExtra(),
            'recordedAt' => $t->getRecordedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * A saved "heater on" is an intent, not a measurement: it must not survive
     * a machine that reports it is idle, a latched fault, or a restart.
     */
    private function shouldClearHeaterIntent(
        Machine $machine,
        MachineTelemetry $telemetry,
        ?MachineStatus $reported,
        bool $markSeen,
    ): bool {
        if (!$markSeen) {
            return false;
        }

        if (null !== $reported && \in_array($reported, [MachineStatus::Idle, MachineStatus::Error], true)) {
            return true;
        }

        $faultCode = $telemetry->getFaultCode();
        if (null !== $faultCode && 0 !== $faultCode) {
            return true;
        }

        // A report after the offline window means the controller restarted or
        // reconnected: a "heater on" saved before that is not trustworthy.
        return $this->connectivity->isOffline($machine);
    }

    /**
     * Repair a lost setpoint on an online, idle machine (never `start`).
     * Ingest must never fail because a command could not be sent.
     */
    private function reconcileTarget(Machine $machine): void
    {
        try {
            $this->reconciler->reconcile($machine);
        } catch (\Throwable $exception) {
            $this->logger->warning('Target reconciliation skipped.', [
                'machine' => $machine->getIdentifier(),
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Firmware "impossible reading" sentinel → UNKNOWN temperature + flag.
     *
     * The Mega reports -273.15 C when its thermistor input is railed (open or
     * shorted divider, `thermistor.cpp`): an invalid reading, not a
     * measurement. Keeping it would fail the range check below and discard the
     * WHOLE frame — losing liveness, the fan/motor channels and the device's
     * own `error` status, so a live machine with a dead probe showed up as
     * offline with a stale temperature. Instead the sample is stored with the
     * temperature UNKNOWN (null) and `extra.sensorFault = true`, so the UI can
     * say the reading is missing while still showing a connected machine.
     *
     * @param array<string,mixed> $payload
     *
     * @return array<string,mixed>
     */
    private function normalizeSensorFault(Machine $machine, array $payload): array
    {
        if (!\array_key_exists('temperature', $payload) || null === $payload['temperature']) {
            return $payload;
        }

        if (!\is_int($payload['temperature']) && !\is_float($payload['temperature'])) {
            return $payload;   // type errors keep their own message
        }

        // Below TEMPERATURE_MIN by far more than any real ambient: the
        // firmware sentinel, never a plausible reading.
        if ((float) $payload['temperature'] > self::TEMPERATURE_MIN - 50.0) {
            // A plausible reading means the probe recovered: the next fault
            // is a NEW episode and is logged again.
            unset($this->sensorFaultLogged[$machine->getId()->toRfc4122()]);

            return $payload;
        }

        $reported = (float) $payload['temperature'];
        $payload['temperature'] = null;
        $extra = \is_array($payload['extra'] ?? null) ? $payload['extra'] : [];
        $extra['sensorFault'] = true;
        $payload['extra'] = $extra;

        // One notice per fault episode, not one per sample (log noise).
        $key = $machine->getId()->toRfc4122();
        if (!isset($this->sensorFaultLogged[$key])) {
            $this->sensorFaultLogged[$key] = true;
            $this->logger->notice('Invalid thermistor reading reported — stored as unknown with a sensor fault (first of this episode).', [
                'machine' => $machine->getIdentifier(),
                'reportedTemperature' => $reported,
            ]);
        }

        return $payload;
    }

    /**
     * Map a raw payload onto a new MachineTelemetry entity. Unknown keys are
     * rejected (payload hygiene); `extra` accepts any JSON object.
     *
     * @param array<string,mixed> $payload
     */
    private function hydrate(Machine $machine, array $payload): MachineTelemetry
    {
        $known = [
            'temperature', 'targetTemperature', 'heaterState', 'motorState',
            'motorSpeed', 'fanState', 'fanSpeed', 'fanSpeedA', 'fanSpeedB', 'faultCode', 'filamentSpeed', 'filamentDiameter',
            'energyConsumption', 'recordedAt', 'extra',
        ];
        $unknown = array_diff(array_keys($payload), $known);
        if ([] !== $unknown) {
            throw new ValidationException('Telemetry payload is invalid.', [
                'payload' => [sprintf('Unknown field(s): %s.', implode(', ', $unknown))],
            ]);
        }

        $telemetry = new MachineTelemetry();
        $telemetry->setMachine($machine);

        $floats = ['temperature', 'targetTemperature', 'filamentSpeed', 'filamentDiameter', 'energyConsumption'];
        foreach ($floats as $floatField) {
            if (\array_key_exists($floatField, $payload) && null !== $payload[$floatField]) {
                if (!\is_int($payload[$floatField]) && !\is_float($payload[$floatField])) {
                    throw $this->typeViolation($floatField, 'number');
                }
                $telemetry->{'set'.ucfirst($floatField)}((float) $payload[$floatField]);
            }
        }

        foreach (['heaterState', 'motorState', 'fanState'] as $boolField) {
            if (\array_key_exists($boolField, $payload) && null !== $payload[$boolField]) {
                if (!\is_bool($payload[$boolField])) {
                    throw $this->typeViolation($boolField, 'boolean');
                }
                $telemetry->{'set'.ucfirst($boolField)}($payload[$boolField]);
            }
        }

        if (\array_key_exists('motorSpeed', $payload) && null !== $payload['motorSpeed']) {
            if (!\is_int($payload['motorSpeed'])) {
                throw $this->typeViolation('motorSpeed', 'integer');
            }
            $telemetry->setMotorSpeed($payload['motorSpeed']);
        }

        // fanSpeed is the linked duty, fanSpeedA/B the per-fan duty (v2). All
        // three reject out-of-range values instead of clamping: a firmware
        // that reports 120 % is broken and must be visible, not hidden.
        foreach (['fanSpeed', 'fanSpeedA', 'fanSpeedB'] as $fanField) {
            if (!\array_key_exists($fanField, $payload) || null === $payload[$fanField]) {
                continue;
            }
            if (!\is_int($payload[$fanField]) || $payload[$fanField] < 0 || $payload[$fanField] > 100) {
                throw $this->typeViolation($fanField, 'integer 0-100');
            }
            $telemetry->{'set'.ucfirst($fanField)}($payload[$fanField]);
        }

        // Shared contract: fanSpeed stays the one fan channel and equals
        // max(A, B). Nothing is invented — the max is taken over the values
        // that WERE reported, and a missing A or B stays NULL.
        $fanA = $telemetry->getFanSpeedA();
        $fanB = $telemetry->getFanSpeedB();
        if (null !== $fanA || null !== $fanB) {
            $highest = (int) max($fanA ?? $fanB, $fanB ?? $fanA);
            $reported = $telemetry->getFanSpeed();
            if (null !== $reported && $reported !== $highest) {
                $this->logger->notice('Device fanSpeed disagrees with fanSpeedA/B; the per-fan values win (fanSpeed = max(A, B)).', [
                    'fanSpeed' => $reported,
                    'fanSpeedA' => $fanA,
                    'fanSpeedB' => $fanB,
                ]);
            }
            $telemetry->setFanSpeed($highest);
        }

        if (\array_key_exists('faultCode', $payload) && null !== $payload['faultCode']) {
            // A JSON string/float/bool is a type error, not a code: only the
            // device's own integer is accepted. Range is checked in validate().
            if (!\is_int($payload['faultCode'])) {
                throw $this->typeViolation('faultCode', 'integer 0-6');
            }
            $telemetry->setFaultCode($payload['faultCode']);
        }

        if (\array_key_exists('extra', $payload) && null !== $payload['extra']) {
            if (!\is_array($payload['extra'])) {
                throw $this->typeViolation('extra', 'object');
            }
            $telemetry->setExtra($payload['extra']);
        }

        if (\array_key_exists('recordedAt', $payload) && null !== $payload['recordedAt']) {
            if (!\is_string($payload['recordedAt'])) {
                throw $this->typeViolation('recordedAt', 'ISO-8601 string');
            }
            try {
                // Normalize the INSTANT to UTC: PostgreSQL stores a naive
                // timestamp, so keeping the device's offset would silently
                // shift the sample (e.g. +02:00 stored as wall-clock UTC).
                $recordedAt = (new \DateTimeImmutable($payload['recordedAt']))
                    ->setTimezone(new \DateTimeZone('UTC'));
            } catch (\Exception) {
                throw $this->typeViolation('recordedAt', 'ISO-8601 string');
            }
            // Devices with drifting clocks must not poison the history with
            // samples from the far future (UTC comparisons; small skew OK).
            if ($recordedAt > (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->add(new \DateInterval(self::RECORDED_AT_FUTURE_TOLERANCE))) {
                throw new ValidationException('Telemetry payload is invalid.', [
                    'recordedAt' => ['This value must not be in the far future.'],
                ]);
            }
            $telemetry->setRecordedAt($recordedAt);
        }

        // `recordedAt` falls back to ingestion time (entity constructor default).

        return $telemetry;
    }

    /**
     * @return array<string, list<string>>
     */
    private function validate(MachineTelemetry $telemetry): array
    {
        $violations = [];

        $numeric = [
            'temperature' => [self::TEMPERATURE_MIN, self::TEMPERATURE_MAX],
            'targetTemperature' => [0.0, self::TEMPERATURE_MAX],
            'filamentSpeed' => [0.0, 50.0],
            'filamentDiameter' => [self::DIAMETER_MIN, self::DIAMETER_MAX],
            'energyConsumption' => [0.0, 1000000.0],
        ];
        foreach ($numeric as $field => [$min, $max]) {
            $value = $telemetry->{'get'.ucfirst($field)}();
            if (null !== $value && ($value < $min || $value > $max)) {
                $violations[$field][] = sprintf('This value must be between %s and %s.', $min, $max);
            }
        }

        $motorSpeed = $telemetry->getMotorSpeed();
        if (null !== $motorSpeed && ($motorSpeed < self::MOTOR_SPEED_MIN || $motorSpeed > self::MOTOR_SPEED_MAX)) {
            $violations['motorSpeed'][] = sprintf(
                'This value must be between %d and %d (percent).',
                self::MOTOR_SPEED_MIN,
                self::MOTOR_SPEED_MAX,
            );
        }

        $faultCode = $telemetry->getFaultCode();
        if (null !== $faultCode && ($faultCode < self::FAULT_CODE_MIN || $faultCode > self::FAULT_CODE_MAX)) {
            $violations['faultCode'][] = sprintf(
                'This value must be between %d and %d (Mega fault code).',
                self::FAULT_CODE_MIN,
                self::FAULT_CODE_MAX,
            );
        }

        // Reject completely empty samples — nothing to store, nothing to plot.
        $hasChannel = null !== $telemetry->getTemperature()
            || null !== $telemetry->getTargetTemperature()
            || null !== $telemetry->getHeaterState()
            || null !== $telemetry->getMotorState()
            || null !== $telemetry->getMotorSpeed()
            || null !== $telemetry->getFanState()
            || null !== $telemetry->getFanSpeed()
            || null !== $telemetry->getFanSpeedA()
            || null !== $telemetry->getFanSpeedB()
            || null !== $telemetry->getFaultCode()
            || null !== $telemetry->getFilamentSpeed()
            || null !== $telemetry->getFilamentDiameter()
            || null !== $telemetry->getEnergyConsumption()
            || null !== $telemetry->getExtra();
        if (!$hasChannel) {
            $violations['payload'][] = 'At least one telemetry channel is required.';
        }

        return $violations;
    }

    private function typeViolation(string $field, string $expected): ValidationException
    {
        return new ValidationException('Telemetry payload is invalid.', [
            $field => [sprintf('This value must be of type %s.', $expected)],
        ]);
    }
}
