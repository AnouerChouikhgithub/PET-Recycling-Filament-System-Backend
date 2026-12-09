<?php

declare(strict_types=1);

namespace App\Service\Machine;

/**
 * Heating phase derived from telemetry, never stored.
 *
 * The phase is a reading of the last samples, not a command state: a client
 * may show it, but the machine is never driven from it.
 */
enum HeatingPhase: string
{
    /** No target, no reading, or the heater is idle below the setpoint. */
    case Off = 'off';

    /** A target is set and the barrel is still being brought up. */
    case HeatingUp = 'heating_up';

    /** Every reading in the last 30 s is within 2 °C of the target. */
    case Holding = 'holding';

    /** The barrel is above the setpoint or falling after a stop. */
    case Cooling = 'cooling';

    /** A fault code is latched (or the machine reports the error state). */
    case Fault = 'fault';
}
