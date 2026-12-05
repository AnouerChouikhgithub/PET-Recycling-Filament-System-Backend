<?php

declare(strict_types=1);

namespace App\Service\Machine;

use App\Api\Exception\MqttUnavailableException;
use App\Api\Exception\ValidationException;
use App\Entity\Machine;
use App\Entity\MachineCommandType;
use App\Entity\MachineStatus;
use App\Service\IoT\MachineCommandService;

/**
 * Turns a saved control intent into the guarded commands that actually reach
 * the machine.
 *
 * Mapping (the firmware has no on/off flag for any of the three outputs):
 *
 *   fans      → setFan <percent>            (0 % = off; the Mega applies its
 *                                            own 100 % safety floor while hot
 *                                            or not idle, and reports what it
 *                                            really applied in telemetry)
 *   motor on  → setMotorSpeed <percent> [+ resume when paused]
 *   motor off → pause                       (stops the motor, the heater keeps
 *                                            regulating — the firmware
 *                                            rejects a 0 % speed command)
 *   heater on → setTargetTemperature <°C> [+ start when idle]
 *   heater off→ stop                        (heating and motor off, COOLING)
 *
 * Only the fields changed by the request are dispatched, so re-saving one
 * tile never re-sends the other two. Dispatch goes through the normal command
 * pipeline (guard → audit → MQTT), so a rejected or unbrokerable command is
 * reported per command instead of being reported as applied.
 */
final class MachineControlDispatcher
{
    /** Every planned command passed the guard and was handed to the broker. */
    public const STATE_SENT = 'sent';

    /** Intended, but nothing was published: the machine is not reachable. */
    public const STATE_OFFLINE = 'offline';

    /** The request changed no switch/value that maps to a command. */
    public const STATE_UNCHANGED = 'unchanged';

    /** Some commands were sent, at least one was rejected or could not publish. */
    public const STATE_PARTIAL = 'partial';

    public function __construct(
        private readonly MachineCommandService $commands,
        private readonly MachineConnectivityService $connectivity,
    ) {
    }

    /**
     * @param array<string, mixed> $payload the control fields changed by this request
     *
     * @return array{state: string, commands: list<array{command: string, value: float|null, state: string, commandId: string|null, error: string|null}>}
     */
    public function dispatch(Machine $machine, array $payload): array
    {
        $plan = $this->plan($machine, $payload);
        if ([] === $plan) {
            return ['state' => self::STATE_UNCHANGED, 'commands' => []];
        }

        // Intent is saved either way; without a reachable machine nothing is
        // published and the API says so instead of pretending.
        if ($this->connectivity->isOffline($machine)) {
            return [
                'state' => self::STATE_OFFLINE,
                'commands' => array_map(
                    static fn (array $step): array => self::result($step, 'not_sent', null, 'Machine is offline — nothing was published.'),
                    $plan,
                ),
            ];
        }

        $results = [];
        $allSent = true;

        foreach ($plan as $step) {
            $command = ['command' => $step['command']->value];
            if (null !== $step['value']) {
                $command['value'] = $step['value'];
            }

            try {
                $sent = $this->commands->dispatch($machine, $command);
                $results[] = self::result($step, 'sent', $sent['commandId'], null);
            } catch (ValidationException $exception) {
                $allSent = false;
                $results[] = self::result($step, 'rejected', null, $exception->getMessage());
            } catch (MqttUnavailableException $exception) {
                $allSent = false;
                $results[] = self::result($step, 'unavailable', null, $exception->getMessage());
            }
        }

        return [
            'state' => $allSent ? self::STATE_SENT : self::STATE_PARTIAL,
            'commands' => $results,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<array{command: MachineCommandType, value: float|null}>
     */
    private function plan(Machine $machine, array $payload): array
    {
        $plan = [];
        $status = $machine->getStatus();

        if (\array_key_exists('fanOn', $payload) || \array_key_exists('fanPercent', $payload)) {
            $percent = $machine->isFanEnabled()
                ? ($machine->getFanPercent() ?? MachineControlService::DEFAULT_FAN_PERCENT)
                : 0;
            $plan[] = ['command' => MachineCommandType::SetFan, 'value' => (float) $percent];
        }

        if (\array_key_exists('motorOn', $payload)
            || \array_key_exists('motorSpeed', $payload)
            || \array_key_exists('motorSteps', $payload)
        ) {
            $speed = $machine->getMotorSpeed() ?? MachineControlService::DEFAULT_MOTOR_SPEED;
            $plan[] = [
                'command' => MachineCommandType::SetMotorSpeed,
                'value' => (float) max(MachineControlService::MOTOR_SPEED_MIN_PERCENT, $speed),
            ];

            if ($machine->isMotorEnabled()) {
                if (MachineStatus::Paused === $status) {
                    $plan[] = ['command' => MachineCommandType::Resume, 'value' => null];
                }
            } elseif ($this->motorStoppable($status)) {
                $plan[] = ['command' => MachineCommandType::Pause, 'value' => null];
            }
        }

        if (\array_key_exists('heaterOn', $payload) || \array_key_exists('targetTemperatureC', $payload)) {
            if ($machine->isHeaterEnabled()) {
                $plan[] = [
                    'command' => MachineCommandType::SetTargetTemperature,
                    'value' => (float) ($machine->getTargetTemperatureC() ?? MachineControlService::DEFAULT_TARGET_C),
                ];
                // `start` only enters HEATING from idle/error; once heating or
                // running the new setpoint is enough.
                if (!\in_array($status, [MachineStatus::Heating, MachineStatus::Extruding, MachineStatus::Paused], true)) {
                    $plan[] = ['command' => MachineCommandType::Start, 'value' => null];
                }
            } elseif ($this->motorStoppable($status)) {
                $plan[] = ['command' => MachineCommandType::Stop, 'value' => null];
            }
        }

        return $plan;
    }

    /** States in which the guard accepts pause/stop (a running session). */
    private function motorStoppable(MachineStatus $status): bool
    {
        return \in_array($status, [MachineStatus::Heating, MachineStatus::Extruding, MachineStatus::Paused], true);
    }

    /**
     * @param array{command: MachineCommandType, value: float|null} $step
     *
     * @return array{command: string, value: float|null, state: string, commandId: string|null, error: string|null}
     */
    private static function result(array $step, string $state, ?string $commandId, ?string $error): array
    {
        return [
            'command' => $step['command']->value,
            'value' => $step['value'],
            'state' => $state,
            'commandId' => $commandId,
            'error' => $error,
        ];
    }
}
