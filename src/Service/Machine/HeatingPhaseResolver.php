<?php

declare(strict_types=1);

namespace App\Service\Machine;

use App\Entity\Machine;
use App\Entity\MachineStatus;
use App\Entity\MachineTelemetry;
use App\Repository\MachineTelemetryRepository;

/**
 * Derives the heating phase from TELEMETRY ONLY:
 *
 *   fault       — a Mega fault code 1-6 is latched (or the machine is in error)
 *   off         — no sample, no temperature, or no reported target
 *   holding     — every reading in the last 30 s is within 2 °C of the target
 *   heating_up  — the heater is on and the barrel is still below the target
 *   cooling     — the barrel is above the target, or falling after a stop
 *
 * "Holding" needs evidence, not one good sample: the run of in-band readings
 * must start at least HOLD_SECONDS before the newest sample. A missing
 * temperature (sensor fault) breaks the run, so a dead probe can never show
 * "holding".
 *
 * Nothing here writes: the phase is computed on read for the machine detail
 * and dashboard views.
 */
final class HeatingPhaseResolver
{
    public const BAND_C = 2.0;
    public const HOLD_SECONDS = 30;

    /** Enough rows for a 30 s window even at two samples per second. */
    private const WINDOW_SAMPLES = 120;
    private const WINDOW_SECONDS = 40;

    /** A drop larger than this between two samples counts as cooling. */
    private const FALLING_C = 0.2;

    public function __construct(private readonly MachineTelemetryRepository $telemetry)
    {
    }

    /**
     * @return array{phase: string, temperatureC: float|null, targetTemperatureC: float|null, holdingSince: string|null}
     */
    public function resolve(Machine $machine, ?MachineTelemetry $latest = null): array
    {
        $latest ??= $this->telemetry->findLatest($machine);

        $view = [
            'phase' => HeatingPhase::Off->value,
            'temperatureC' => $latest?->getTemperature(),
            'targetTemperatureC' => $latest?->getTargetTemperature(),
            'holdingSince' => null,
        ];

        if (null === $latest) {
            return $view;
        }

        $faultCode = $latest->getFaultCode();
        if (MachineStatus::Error === $machine->getStatus() || (null !== $faultCode && 0 !== $faultCode)) {
            $view['phase'] = HeatingPhase::Fault->value;

            return $view;
        }

        $temperature = $latest->getTemperature();
        $target = $latest->getTargetTemperature();
        if (null === $temperature || null === $target) {
            return $view;
        }

        // Newest first, one window that can prove 30 s of holding.
        $history = $this->telemetry->findHistory(
            $machine,
            self::WINDOW_SAMPLES,
            0,
            $latest->getRecordedAt()->sub(new \DateInterval(sprintf('PT%dS', self::WINDOW_SECONDS))),
        );

        $holdingSince = $this->holdingSince(array_reverse($history), $target, $latest->getRecordedAt());
        if (null !== $holdingSince) {
            $view['phase'] = HeatingPhase::Holding->value;
            $view['holdingSince'] = $holdingSince->format(\DateTimeInterface::ATOM);

            return $view;
        }

        $heater = $latest->getHeaterState();
        if (true === $heater) {
            // Above the band with the heater still on is an overshoot: the
            // heat has to come off, so this is reported as cooling.
            $view['phase'] = $temperature > $target + self::BAND_C
                ? HeatingPhase::Cooling->value
                : HeatingPhase::HeatingUp->value;

            return $view;
        }

        if ($this->isFalling($history, $temperature) || $temperature > $target + self::BAND_C) {
            $view['phase'] = HeatingPhase::Cooling->value;

            return $view;
        }

        if (null === $heater && $temperature < $target - self::BAND_C) {
            // The device did not report the heater state. A reading well below
            // the setpoint that is not falling can only be a heat-up.
            $view['phase'] = HeatingPhase::HeatingUp->value;
        }

        return $view;
    }

    /**
     * When the current run of in-band readings began, or null when the run is
     * too short (or was broken by a missing/out-of-band reading).
     *
     * @param list<MachineTelemetry> $samples oldest first
     */
    private function holdingSince(array $samples, float $target, \DateTimeImmutable $anchor): ?\DateTimeImmutable
    {
        $since = null;

        foreach ($samples as $sample) {
            $temperature = $sample->getTemperature();
            if (null === $temperature || abs($temperature - $target) > self::BAND_C) {
                $since = null;
                continue;
            }

            $since ??= $sample->getRecordedAt();
        }

        if (null === $since) {
            return null;
        }

        $cutoff = $anchor->sub(new \DateInterval(sprintf('PT%dS', self::HOLD_SECONDS)));

        return $since <= $cutoff ? $since : null;
    }

    /**
     * True when the newest reading is lower than the previous reported one by
     * more than FALLING_C.
     *
     * @param list<MachineTelemetry> $history newest first
     */
    private function isFalling(array $history, float $temperature): bool
    {
        $skippedLatest = false;

        foreach ($history as $sample) {
            if (!$skippedLatest) {
                $skippedLatest = true;
                continue;
            }

            $previous = $sample->getTemperature();
            if (null === $previous) {
                continue;
            }

            return $temperature < $previous - self::FALLING_C;
        }

        return false;
    }
}
