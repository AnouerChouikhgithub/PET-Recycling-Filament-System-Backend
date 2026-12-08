<?php

declare(strict_types=1);

namespace App\Service\IoT;

/**
 * Plain-language text for a device `command_ack` reason code.
 *
 * The device sends a NUMBER on the wire; the API and the UIs must never show
 * a raw code to an operator. This is the single code-to-text table for ack
 * reasons, the same way FaultCodeTable is the one for fault codes.
 *
 * Shared contract (v2): 1 unsupported, 2 invalid state, 3 invalid value,
 * 7 expired, 8 timeout, 9 unhealthy. 0 is the device's "accepted" reason.
 *
 * A code that is not listed here returns NULL text: the raw code is still
 * stored and exposed, but nothing is invented for it.
 */
final class AckReason
{
    public const ACCEPTED = 0;
    public const UNSUPPORTED = 1;
    public const INVALID_STATE = 2;
    public const INVALID_VALUE = 3;
    public const EXPIRED = 7;
    public const TIMEOUT = 8;
    public const UNHEALTHY = 9;

    /** @var array<int, string> */
    private const TEXTS = [
        self::ACCEPTED => 'The device accepted the command.',
        self::UNSUPPORTED => 'The device does not support this command.',
        self::INVALID_STATE => 'The device refused it: the machine is in the wrong state for this command.',
        self::INVALID_VALUE => 'The device refused it: the value is outside the range the machine accepts.',
        self::EXPIRED => 'The device did not run it: the command had already expired.',
        self::TIMEOUT => 'The device did not answer in time.',
        self::UNHEALTHY => 'The device refused it: the machine reports itself as unhealthy.',
    ];

    /**
     * Plain sentence for a code, or null when nothing (or an unknown code)
     * was reported. NULL means "not reported" and is never treated as 0.
     */
    public static function describe(?int $code): ?string
    {
        if (null === $code) {
            return null;
        }

        return self::TEXTS[$code] ?? null;
    }

    /** True for every code this table explains. */
    public static function isKnown(?int $code): bool
    {
        return null !== $code && \array_key_exists($code, self::TEXTS);
    }
}
