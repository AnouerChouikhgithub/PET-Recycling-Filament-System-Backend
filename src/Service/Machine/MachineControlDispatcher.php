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
 *   fans, linked (fanLinked true, the default)
 *             → setFan <percent>            (one duty for both fans; 0 % = off.
 *                                            The Mega applies its own 100 %
 *                                            safety floor while hot or not idle
 *                                            and reports what it really applied)
 *   fans, unlinked (fanLinked false)
 *             → setFanA <percent> + setFanB <percent>
 *                                           (each fan gets its own command)
 *   motor on  → setMotorSpeed <percent> [+ resume when paused]
 *   motor off → pause                       (stops the motor, the heater keeps
 *                                            regulating — the firmware
 *                                            rejects a 0 % speed command)
 *   motor speed only
 *             → setMotorSpeed               (a speed change never resumes a
 *                                            paused session)
 *   heater on → setTargetTemperature <°C> [+ start when idle]
 *   heater off→ stop                        (heating and motor off, COOLING)
 *   targetTemperatureC present
 *             → setTargetTemperature only    (never `start`: the Mega stores the
 *                                            setpoint and does not heat until
 *                                            an explicit start)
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
     * @return array{state: string, commands: list<array{command: string, value: float|null, state: string, commandId: string|null, error: string|null}>, message: string}
     */
    public function dispatch(Machine $machine, array $payload): array
    {
        $plan = $this->plan($machine, $payload);
        if ([] === $plan) {
            // A no-op must LOOK like a no-op. Before this, an empty or refused
            // plan answered 200 with `state: unchanged` and no explanation, so
            // the operator could not tell "sent" from "nothing happened".
            return [
                'state' => self::STATE_UNCHANGED,
                'commands' => [],
                'message' => $this->unchangedMessage($payload),
            ];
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
                'message' => 'Machine is offline — the values were saved, but no command was published.',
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
            'message' => $allSent
                ? 'All commands were published to the broker. A device acknowledgement is still required.'
                : 'Some commands were published; at least one was refused or could not be published.',
        ];
    }

    /**
     * One plain sentence for an empty plan, so "nothing was sent" is never
     * silent.
     *
     * @param array<string, mixed> $payload
     */
    private function unchangedMessage(array $payload): string
    {
        if (false === ($payload['heaterOn'] ?? null)) {
            return 'No command was sent: the machine is not heating or running, so there is nothing to stop.';
        }

        return 'No command was sent: this request needs no change on the machine.';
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

        /*
         * Fans. The saved linkage decides WHICH command is sent, never how many
         * fans the operator asked about: linked sends one `setFan`, unlinked
         * sends `setFanA` and `setFanB`. A fan with no saved duty falls back to
         * the documented default, and an "off" state sends 0 % rather than
         * guessing a speed.
         */
        if ([] !== array_intersect(['fanOn', 'fanPercent', 'fanAPercent', 'fanBPercent', 'fanLinked'], array_keys($payload))) {
            if ($machine->isFanLinked()) {
                $linked = $machine->isFanEnabled()
                    ? ($machine->getFanPercent() ?? MachineControlService::DEFAULT_FAN_PERCENT)
                    : 0;
                $plan[] = ['command' => MachineCommandType::SetFan, 'value' => (float) $linked];
            } else {
                $fanA = $machine->isFanEnabled()
                    ? ($machine->getFanAPercent() ?? MachineControlService::DEFAULT_FAN_PERCENT)
                    : 0;
                $fanB = $machine->isFanEnabled()
                    ? ($machine->getFanBPercent() ?? MachineControlService::DEFAULT_FAN_PERCENT)
                    : 0;
                $plan[] = ['command' => MachineCommandType::SetFanA, 'value' => (float) $fanA];
                $plan[] = ['command' => MachineCommandType::SetFanB, 'value' => (float) $fanB];
            }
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
                // `resume` is the motor ON switch, not a side effect of a speed
                // change: a new speed must never restart a paused session.
                if (\array_key_exists('motorOn', $payload) && MachineStatus::Paused === $status) {
                    $plan[] = ['command' => MachineCommandType::Resume, 'value' => null];
                }
            } elseif ($this->motorStoppable($status)) {
                $plan[] = ['command' => MachineCommandType::Pause, 'value' => null];
            }
        }

        $targetDispatched = false;

        if (true === ($payload['heaterOn'] ?? null) && null !== $machine->getTargetTemperatureC()) {
            // Heater ON = set the saved setpoint, then `start` when the machine
            // is not already heating/running/paused.
            $plan[] = [
                'command' => MachineCommandType::SetTargetTemperature,
                'value' => (float) $machine->getTargetTemperatureC(),
            ];
            $targetDispatched = true;

            if (!\in_array($status, [MachineStatus::Heating, MachineStatus::Extruding, MachineStatus::Paused], true)) {
                $plan[] = ['command' => MachineCommandType::Start, 'value' => null];
            }
        }

        // A target on its own is ALWAYS sent (the Mega stores it and does not
        // heat until an explicit start), and it never implies `start`.
        if (\array_key_exists('targetTemperatureC', $payload)
            && !$targetDispatched
            && null !== $machine->getTargetTemperatureC()
        ) {
            $plan[] = [
                'command' => MachineCommandType::SetTargetTemperature,
                'value' => (float) $machine->getTargetTemperatureC(),
            ];
        }

        if (false === ($payload['heaterOn'] ?? null) && $this->motorStoppable($status)) {
            // Heater OFF = stop (heating and motor off, COOLING).
            $plan[] = ['command' => MachineCommandType::Stop, 'value' => null];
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
