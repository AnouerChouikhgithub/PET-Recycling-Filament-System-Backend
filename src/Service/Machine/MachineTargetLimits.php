<?php

declare(strict_types=1);

namespace App\Service\Machine;

use App\Api\Exception\ValidationException;

/**
 * The ONE place that decides which heater target the API accepts.
 *
 * The firmware still allows 20-260 °C (mega-controller/config.h). The API
 * accepts at most 250 °C by default, and that cap is a deployment value
 * (MACHINE_TARGET_MAX_C) so a site can tighten it without a redeploy.
 *
 * Tightening only: the configured value is clamped into
 * [FIRMWARE_TARGET_MIN_C, FIRMWARE_TARGET_MAX_C]. A typo such as 300 or 5 can
 * never widen what the firmware allows, and the limit the guard and the
 * controls service use is always the same number.
 */
final class MachineTargetLimits
{
    /** Firmware TARGET_MIN_C (mega-controller/config.h) — never loosened here. */
    public const FIRMWARE_TARGET_MIN_C = 20;

    /** Firmware TARGET_MAX_C — never loosened here. */
    public const FIRMWARE_TARGET_MAX_C = 260;

    /** Accepted cap when MACHINE_TARGET_MAX_C is not set. */
    public const DEFAULT_TARGET_MAX_C = 250;

    public function __construct(private readonly int $configuredMaxC = self::DEFAULT_TARGET_MAX_C)
    {
    }

    /** The highest target the API accepts, after the tightening clamp. */
    public function maxC(): int
    {
        return max(
            self::FIRMWARE_TARGET_MIN_C,
            min($this->configuredMaxC, self::FIRMWARE_TARGET_MAX_C),
        );
    }

    /**
     * @throws ValidationException with one plain sentence for the operator
     */
    public function assertAccepts(int $targetC): void
    {
        if ($targetC >= self::FIRMWARE_TARGET_MIN_C && $targetC <= $this->maxC()) {
            return;
        }

        throw new ValidationException('The target temperature is not accepted.', [
            'targetTemperatureC' => [sprintf(
                'The target temperature must be between %d and %d °C.',
                self::FIRMWARE_TARGET_MIN_C,
                $this->maxC(),
            )],
        ]);
    }
}
