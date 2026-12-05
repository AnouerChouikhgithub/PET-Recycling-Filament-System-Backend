<?php

declare(strict_types=1);

namespace App\Service\Machine;

use App\Api\Exception\ValidationException;
use App\Entity\Machine;
use App\Entity\MachineCommandAudit;
use App\Entity\MachineStatus;
use App\Repository\MachineCommandAuditRepository;
use App\Repository\MachineTelemetryRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Operator control intent for a machine: cooling fans on/off + duty, stepper
 * motor on/off + speed (travel is reserved for the driver/Vref work), and the
 * heater target.
 *
 * Saving a control does two things, in this order:
 *
 *   1. persists the INTENT (so web/mobile agree and a reload shows it);
 *   2. dispatches the matching guarded command through
 *      MachineControlDispatcher (guard → audit → MQTT).
 *
 * The view therefore carries three separate truths:
 *   desired  — what the operator asked for (the stored columns);
 *   dispatch — what happened to the command this request produced;
 *   applied  — what the machine last REPORTED (telemetry) and whether the
 *              device acknowledged the command (`acks`, from command_ack).
 *
 * Nothing here is a measurement: applied values are telemetry, and a missing
 * telemetry channel stays null instead of being inferred from intent.
 */
final class MachineControlService
{
    /** Firmware TARGET_MIN_C / TARGET_MAX_C (mega-controller/config.h). */
    public const TARGET_MIN_C = 20;
    public const TARGET_MAX_C = 260;

    /** PET setpoint used when the heater is switched on with no target set. */
    public const DEFAULT_TARGET_C = 245;

    /** Fan duty is the same 0–100 % scale the firmware uses for setFan. */
    public const FAN_MIN_PERCENT = 0;
    public const FAN_MAX_PERCENT = 100;
    /** Full cooling when the fans are switched on with no duty set. */
    public const DEFAULT_FAN_PERCENT = 100;

    /**
     * Stepper speed is percent of full scale (100 % = 2500 steps/s).
     * 0 % is not a speed on the wire — the firmware rejects it — so "off" is
     * dispatched as `pause` and 1 % is the slowest commandable speed.
     */
    public const MOTOR_SPEED_MIN_PERCENT = 1;
    public const MOTOR_SPEED_MAX_PERCENT = 100;
    public const DEFAULT_MOTOR_SPEED = 50;

    /** Stepper travel in steps; 1 is the smallest meaningful move. */
    public const MOTOR_MIN_STEPS = 1;
    public const MOTOR_MAX_STEPS = 1_000_000;
    /** One revolution of a 1.8° stepper when switched on with no travel set. */
    public const DEFAULT_MOTOR_STEPS = 200;

    private const FIELDS = [
        'fanOn',
        'motorOn',
        'heaterOn',
        'targetTemperatureC',
        'fanPercent',
        'motorSpeed',
        'motorSteps',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MachineControlDispatcher $dispatcher,
        private readonly MachineTelemetryRepository $telemetry,
        private readonly MachineCommandAuditRepository $audits,
    ) {
    }

    /**
     * @return array{
     *     fanOn: bool, motorOn: bool, heaterOn: bool,
     *     targetTemperatureC: int|null, fanPercent: int|null,
     *     motorSpeed: int|null, motorSteps: int|null, updatedAt: string|null,
     *     applied: array<string, mixed>,
     *     acks: array<string, array<string, mixed>>,
     *     dispatch: array<string, mixed>|null
     * }
     */
    public function view(Machine $machine): array
    {
        $latest = $this->telemetry->findLatest($machine);

        return [
            'fanOn' => $machine->isFanEnabled(),
            'motorOn' => $machine->isMotorEnabled(),
            'heaterOn' => $machine->isHeaterEnabled(),
            'targetTemperatureC' => $machine->getTargetTemperatureC(),
            'fanPercent' => $machine->getFanPercent(),
            'motorSpeed' => $machine->getMotorSpeed(),
            'motorSteps' => $machine->getMotorSteps(),
            'updatedAt' => $machine->getControlsUpdatedAt()?->format(\DateTimeInterface::ATOM),
            'applied' => [
                'machineStatus' => $machine->getStatus()->value,
                'fanPercent' => $latest?->getFanSpeed(),
                'motorPercent' => $latest?->getMotorSpeed(),
                'temperatureC' => $latest?->getTemperature(),
                'targetTemperatureC' => $latest?->getTargetTemperature(),
                'heaterOn' => $latest?->getHeaterState(),
                'motorOn' => $latest?->getMotorState(),
                'fanOn' => $latest?->getFanState(),
                'sampledAt' => $latest?->getRecordedAt()->format(\DateTimeInterface::ATOM),
            ],
            'acks' => $this->acks($machine),
            'dispatch' => null,
        ];
    }

    /**
     * Apply a partial update (any subset of the three switches, their values
     * and the heater target), then dispatch what changed.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function update(Machine $machine, array $payload): array
    {
        if ([] === $payload) {
            throw new ValidationException('The provided data is invalid.', [
                'controls' => ['Provide at least one of: fanOn, motorOn, heaterOn, targetTemperatureC, fanPercent, motorSpeed, motorSteps.'],
            ]);
        }

        $unknown = array_diff(array_keys($payload), self::FIELDS);
        if ([] !== $unknown) {
            throw new ValidationException('The provided data is invalid.', [
                'payload' => [sprintf('Unknown field(s): %s.', implode(', ', $unknown))],
            ]);
        }

        foreach (['fanOn', 'motorOn', 'heaterOn'] as $field) {
            if (\array_key_exists($field, $payload) && !\is_bool($payload[$field])) {
                throw new ValidationException('The provided data is invalid.', [
                    $field => ['Must be true or false.'],
                ]);
            }
        }

        $target = \array_key_exists('targetTemperatureC', $payload)
            ? $this->parseTarget($payload['targetTemperatureC'])
            : null;
        $fanPercent = \array_key_exists('fanPercent', $payload)
            ? $this->parseInteger('fanPercent', $payload['fanPercent'], self::FAN_MIN_PERCENT, self::FAN_MAX_PERCENT, '%')
            : null;
        $motorSpeed = \array_key_exists('motorSpeed', $payload)
            ? $this->parseInteger('motorSpeed', $payload['motorSpeed'], self::MOTOR_SPEED_MIN_PERCENT, self::MOTOR_SPEED_MAX_PERCENT, '%')
            : null;
        $motorSteps = \array_key_exists('motorSteps', $payload)
            ? $this->parseInteger('motorSteps', $payload['motorSteps'], self::MOTOR_MIN_STEPS, self::MOTOR_MAX_STEPS, 'steps')
            : null;

        if (\array_key_exists('fanOn', $payload)) {
            $machine->setFanEnabled($payload['fanOn']);
        }
        if (\array_key_exists('motorOn', $payload)) {
            $machine->setMotorEnabled($payload['motorOn']);
        }
        if (\array_key_exists('heaterOn', $payload)) {
            $machine->setHeaterEnabled($payload['heaterOn']);
        }
        if (\array_key_exists('targetTemperatureC', $payload)) {
            $machine->setTargetTemperatureC($target);
        }
        if (\array_key_exists('fanPercent', $payload)) {
            $machine->setFanPercent($fanPercent);
        }
        if (\array_key_exists('motorSpeed', $payload)) {
            $machine->setMotorSpeed($motorSpeed);
        }
        if (\array_key_exists('motorSteps', $payload)) {
            $machine->setMotorSteps($motorSteps);
        }

        // Switching something on with no value anywhere would leave the
        // operator with an "on" that does nothing — use the documented default.
        if ($machine->isHeaterEnabled() && null === $machine->getTargetTemperatureC()) {
            $machine->setTargetTemperatureC(self::DEFAULT_TARGET_C);
        }
        if ($machine->isFanEnabled() && null === $machine->getFanPercent()) {
            $machine->setFanPercent(self::DEFAULT_FAN_PERCENT);
        }
        if ($machine->isMotorEnabled() && null === $machine->getMotorSpeed()) {
            $machine->setMotorSpeed(self::DEFAULT_MOTOR_SPEED);
        }
        if ($machine->isMotorEnabled() && null === $machine->getMotorSteps()) {
            $machine->setMotorSteps(self::DEFAULT_MOTOR_STEPS);
        }

        /*
         * `stop` is the only command that ends heating, and the firmware stops
         * the motor with it. Keep the saved intent honest: switching the
         * heater off ends the motor too, instead of leaving a motor "on" that
         * the device has already stopped.
         */
        if (\array_key_exists('heaterOn', $payload) && false === $payload['heaterOn']) {
            $machine->setMotorEnabled(false);
        }

        $machine->touchControls();
        $this->em->flush();

        $dispatch = $this->dispatcher->dispatch($machine, $payload);
        $this->em->flush();

        $view = $this->view($machine);
        $view['dispatch'] = $dispatch;

        return $view;
    }

    /**
     * Latest ACKED/PENDING command per type, newest first, bounded.
     *
     * @return array<string, array{command: string, value: float|null, state: string, sentAt: string, acknowledgedAt: string|null}>
     */
    private function acks(Machine $machine): array
    {
        $acks = [];

        foreach ($this->audits->findRecentForMachine($machine) as $audit) {
            \assert($audit instanceof MachineCommandAudit);
            $name = $audit->getCommand()->value;

            if (\array_key_exists($name, $acks)) {
                continue;
            }

            $acks[$name] = [
                'command' => $name,
                'value' => $audit->getValue(),
                'state' => $audit->isAcknowledged() ? ($audit->getAckStatus() ?? 'pending') : 'pending',
                'sentAt' => $audit->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'acknowledgedAt' => $audit->getAcknowledgedAt()?->format(\DateTimeInterface::ATOM),
            ];

            if (\count($acks) >= 6) {
                break;
            }
        }

        return $acks;
    }

    /** @param mixed $value raw JSON value */
    private function parseTarget(mixed $value): ?int
    {
        if (null === $value) {
            return null;
        }

        return $this->parseNumber('targetTemperatureC', $value, self::TARGET_MIN_C, self::TARGET_MAX_C, '°C');
    }

    /** @param mixed $value raw JSON value */
    private function parseInteger(string $field, mixed $value, int $min, int $max, string $unit): ?int
    {
        if (null === $value) {
            return null;
        }

        return $this->parseNumber($field, $value, $min, $max, $unit);
    }

    /** @param mixed $value raw JSON value */
    private function parseNumber(string $field, mixed $value, int $min, int $max, string $unit): int
    {
        if (!\is_int($value) && !\is_float($value)) {
            throw new ValidationException('The provided data is invalid.', [
                $field => [sprintf('Must be a number of %s, or null.', $unit)],
            ]);
        }

        if (\is_float($value) && floor($value) !== $value) {
            throw new ValidationException('The provided data is invalid.', [
                $field => [sprintf('Must be a whole number of %s.', $unit)],
            ]);
        }

        $number = (int) $value;
        if ($number < $min || $number > $max) {
            throw new ValidationException('The provided data is invalid.', [
                $field => [sprintf('Must be between %d and %d %s.', $min, $max, $unit)],
            ]);
        }

        return $number;
    }
}
