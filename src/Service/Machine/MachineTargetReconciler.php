<?php

declare(strict_types=1);

namespace App\Service\Machine;

use App\Entity\Machine;
use App\Entity\MachineCommandType;
use App\Entity\MachineStatus;
use App\Repository\MachineCommandAuditRepository;
use App\Repository\MachineTelemetryRepository;
use App\Service\IoT\MachineCommandService;

/**
 * Re-sends a saved setpoint that the machine is not using.
 *
 * A setpoint can be lost by a reset, a reconnect, or a command that never
 * reached the device. When the machine is ONLINE, IDLE and its telemetry is
 * fresh, a reported target that differs from the saved one by 1 °C or more is
 * repaired with `setTargetTemperature` ONLY — never `start`: re-sending a
 * setpoint must not begin heating.
 *
 * Rate limit: at most one repair per INTERVAL_SECONDS. The last
 * setTargetTemperature audit row (user or automatic) is the clock, so the
 * attempt is persisted, visible in the audit trail, and shared by every
 * process that ingests telemetry.
 */
final class MachineTargetReconciler
{
    /** A sample older than this cannot prove what the machine is doing now. */
    public const TELEMETRY_FRESH_SECONDS = 10;

    /** Below this difference the values are considered equal. */
    public const MIN_DIFFERENCE_C = 1.0;

    /** At most one automatic setpoint per machine per five minutes. */
    public const INTERVAL_SECONDS = 300;

    public function __construct(
        private readonly MachineTelemetryRepository $telemetry,
        private readonly MachineCommandAuditRepository $audits,
        private readonly MachineCommandService $commands,
        private readonly MachineConnectivityService $connectivity,
    ) {
    }

    /**
     * @return array<string, mixed>|null the dispatch view, or null when nothing was sent
     */
    public function reconcile(Machine $machine, ?\DateTimeImmutable $now = null): ?array
    {
        $now ??= new \DateTimeImmutable();

        if ($this->connectivity->isOffline($machine, $now)) {
            return null;
        }

        // Idle only: re-sending a setpoint while the machine heats or extrudes
        // would race the running process.
        if (MachineStatus::Idle !== $machine->getStatus()) {
            return null;
        }

        $latest = $this->telemetry->findLatest($machine);
        if (null === $latest) {
            return null;
        }

        $age = $now->getTimestamp() - $latest->getRecordedAt()->getTimestamp();
        if ($age < 0 || $age > self::TELEMETRY_FRESH_SECONDS) {
            return null;
        }

        $saved = $machine->getTargetTemperatureC();
        $reported = $latest->getTargetTemperature();
        if (null === $saved || null === $reported) {
            return null;
        }

        if (abs($saved - $reported) < self::MIN_DIFFERENCE_C) {
            return null;
        }

        $last = $this->audits->findLatestForMachineAndType($machine, MachineCommandType::SetTargetTemperature);
        if (null !== $last && $now->getTimestamp() - $last->getCreatedAt()->getTimestamp() < self::INTERVAL_SECONDS) {
            return null;
        }

        return $this->commands->dispatch($machine, [
            'command' => MachineCommandType::SetTargetTemperature->value,
            'value' => (float) $saved,
        ]);
    }
}
