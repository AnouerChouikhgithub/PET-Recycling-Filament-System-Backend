<?php

declare(strict_types=1);

namespace App\Service\Agent;

/**
 * EXACT-MATCH fault-code explanation table (the exact match is the injection barrier: the
 * exact match is the injection barrier - any code not listed here returns
 * known:false and the model must not invent a meaning).
 *
 * DECIDED (session 1): start with the five device-reportable lifecycle
 * states, the derived-offline wording, and the numeric device fault codes
 * already published in the README API contract. Extend only as real firmware
 * fault codes land.
 */
final class FaultCodeTable
{
    private const ENTRIES = [
        'IDLE' => [
            'title' => 'Idle',
            'meaning' => 'The machine is on and reachable but not running a process.',
            'safeUserActions' => ['Start a recycling session from the machine controls.'],
        ],
        'HEATING' => [
            'title' => 'Heating',
            'meaning' => 'The heater is bringing the barrel up to the target temperature.',
            'safeUserActions' => ['Wait for the target temperature before starting to extrude.'],
        ],
        'EXTRUDING' => [
            'title' => 'Extruding',
            'meaning' => 'The machine is actively extruding filament.',
            'safeUserActions' => ['Monitor the dashboard while filament is produced.'],
        ],
        'PAUSED' => [
            'title' => 'Paused',
            'meaning' => 'A running process is paused and can be resumed.',
            'safeUserActions' => ['Resume from the machine controls when ready.'],
        ],
        'ERROR' => [
            'title' => 'Error',
            'meaning' => 'The device reported an error state. Details may exist in recent events.',
            'safeUserActions' => ['Check recent events, then stop the machine from the controls if it does not recover.'],
        ],
        'OFFLINE' => [
            'title' => 'Offline (derived)',
            'meaning' => 'No fresh report has arrived within the offline window; the last state may no longer be valid.',
            'safeUserActions' => ['Check power and the network, then wait until the machine reports again.'],
        ],
        // Numeric Mega FaultCode values (safety.h). 0 is a REAL report from
        // the device ("no fault"); a missing code is NULL and is never 0.
        '0' => [
            'title' => 'No fault',
            'meaning' => 'The Mega reports fault code 0 (NONE): no safety fault is latched.',
            'safeUserActions' => ['No action needed; the machine reports no fault.'],
        ],
        '1' => [
            'title' => 'Sensor fault',
            'meaning' => 'The thermistor reading was implausible (railed, out of range or changing too fast), so the Mega latched a sensor fault.',
            'safeUserActions' => [
                'Check the thermistor and its wiring at A7 before heating again.',
                'Do not clear the latch until the reading is plausible.',
            ],
        ],
        '2' => [
            'title' => 'Hard over-temperature',
            'meaning' => 'The barrel reached 260 °C, so the Mega cut the heater and latched an over-temperature fault.',
            'safeUserActions' => [
                'Let the barrel cool below 260 °C.',
                'Check that the reported temperature matches the real barrel before clearing.',
            ],
        ],
        '3' => [
            'title' => 'Heater no-rise',
            'meaning' => 'The heater ran at 90 % duty or more for 10 s with less than 5 °C rise, so the Mega latched a no-rise fault.',
            'safeUserActions' => [
                'Check the heater supply and the BTS7960 wiring.',
                'Do not retry heating until the cause is found.',
            ],
        ],
        '4' => [
            'title' => 'Thermal runaway',
            'meaning' => 'The barrel stayed more than 5 °C above the setpoint for 10 s, so the Mega latched a thermal-runaway fault.',
            'safeUserActions' => [
                'Switch the machine off and inspect the heater drive.',
                'Do not clear the latch until the barrel is below 255 °C.',
            ],
        ],
        '5' => [
            'title' => 'Cold-extrusion interlock',
            'meaning' => 'The motor was requested below the operating temperature window, so the Mega refused and stopped the motor.',
            'safeUserActions' => ['Wait for the barrel to reach the operating window before extruding.'],
        ],
        '6' => [
            'title' => 'Watchdog',
            'meaning' => 'The controller watchdog fired, so the Mega reset itself and latched a watchdog fault.',
            'safeUserActions' => [
                'Check the controller power supply and why it stopped responding.',
                'Do not resume until it reports valid telemetry again.',
            ],
        ],
    ];

    /**
     * Exact match, case-insensitive on a strict-charset code. Anything else
     * is unknown - lookups never guess and never free-text-match.
     *
     * @return array<string, mixed> {title,meaning,safeUserActions} or {known:false}
     */
    public static function lookup(string $faultCode): array
    {
        $code = strtoupper(trim($faultCode));

        return self::ENTRIES[$code] ?? ['known' => false];
    }

    /**
     * JSON view of one numeric Mega fault code, or null when the device did
     * not report one. This is the single code-to-text table: the API ships
     * this shape so every client renders the same name and guidance.
     *
     * NULL means "not reported" and is NOT the same as code 0 ("no fault").
     *
     * @return array{code: int, title: string, meaning: string, safeUserActions: list<string>}|null
     */
    public static function describe(?int $code): ?array
    {
        if (null === $code) {
            return null;
        }

        $entry = self::ENTRIES[(string) $code] ?? null;
        if (null === $entry) {
            return null;
        }

        return [
            'code' => $code,
            'title' => $entry['title'],
            'meaning' => $entry['meaning'],
            'safeUserActions' => $entry['safeUserActions'],
        ];
    }
}
