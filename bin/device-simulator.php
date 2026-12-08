<?php

declare(strict_types=1);

/**
 * 3awedlou — DEVICE SIMULATOR (SIMULATED DATA, never a real machine).
 *
 * Stands in for the ESP32 gateway so the web and mobile apps can be exercised
 * without hardware. It speaks exactly the contract documented in README.md
 * ("MQTT contract") and in the firmware repo's `docs/uart-protocol.md`
 * ("MQTT mapping"):
 *
 *   publish  {prefix}/machines/{identifier}/telemetry   sensor samples
 *   publish  {prefix}/machines/{identifier}/status      {"online": true|false}
 *   publish  {prefix}/machines/{identifier}/events      {"type":"command_ack",...}
 *   subscribe {prefix}/machines/{identifier}/commands   backend commands
 *
 * Every telemetry sample carries `extra.simulated = true` and a fixed
 * `extra.source`, so simulated rows are always distinguishable from hardware
 * rows in the database and in the API.
 *
 * SAFETY
 *   * Refuses any broker that is not loopback (127.0.0.1 / ::1 / localhost):
 *     this tool is for a local development broker only.
 *   * The password comes from MQTT_DEVICE_PASSWORD (never from argv) and is
 *     never printed.
 *   * Nothing here touches the database — it only talks MQTT.
 *
 * USAGE
 *   $env:MQTT_DEVICE_PASSWORD = '<broker password>'
 *   php bin/device-simulator.php --machine=3awedlou-001
 *   php bin/device-simulator.php --machine=3awedlou-001 --count=5 --interval=1
 *
 * OPTIONS
 *   --machine=<id>      Machine.identifier; ALSO the broker username (ACL: %u)
 *   --host=<host>       default 127.0.0.1 (loopback only)
 *   --port=<port>       default 1883
 *   --prefix=<prefix>   default 3awedlou (must match MQTT_PREFIX and the ACL)
 *   --interval=<sec>    telemetry period, default 2
 *   --count=<n>         stop after n telemetry samples (0 = until Ctrl+C)
 *
 * COMMAND ACK REASON CODES (shared contract, same numbers the Mega must send)
 *   0 accepted
 *   1 unsupported   — command the machine cannot execute
 *   2 invalid state — the machine is in the wrong state for this command
 *   3 invalid value — value outside the command's documented range
 *                     (includes setMotorSpeed 0: use stop/pause)
 *   7 expired       — expiresAt already passed when the command arrived
 *   8 timeout       — the gateway gave up waiting for the machine
 *   9 unhealthy     — the machine reports itself as unhealthy
 */

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;

require dirname(__DIR__).'/vendor/autoload.php';

const SIM_ACK_ACCEPTED = 0;
const SIM_ACK_UNSUPPORTED = 1;
const SIM_ACK_INVALID_STATE = 2;
const SIM_ACK_INVALID_VALUE = 3;
const SIM_ACK_EXPIRED = 7;
const SIM_ACK_TIMEOUT = 8;
const SIM_ACK_UNHEALTHY = 9;

const SIM_TEMPERATURE_MIN = 20.0;
const SIM_TEMPERATURE_MAX = 260.0;
const SIM_COMMANDS_WITHOUT_VALUE = ['start', 'pause', 'resume', 'stop'];

/**
 * @param list<string> $argv
 *
 * @return array<string, string>
 */
function simParseOptions(array $argv): array
{
    $options = [];
    foreach (array_slice($argv, 1) as $argument) {
        if (!preg_match('/^--([a-z-]+)=(.*)$/', $argument, $matches)) {
            fwrite(STDERR, sprintf("Unrecognised argument \"%s\". Use --name=value.\n", $argument));
            exit(2);
        }
        $options[$matches[1]] = $matches[2];
    }

    return $options;
}

/**
 * The simulator is a DEVELOPMENT tool: it must only ever reach a broker on
 * this machine. A LAN/public broker would put a fake device on a real network.
 */
function simAssertLoopback(string $host): void
{
    $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
        || str_starts_with($host, '127.');

    if (!$isLoopback) {
        fwrite(STDERR, sprintf(
            "Refusing to run against \"%s\": the device simulator is loopback-only (use 127.0.0.1).\n",
            $host,
        ));
        exit(2);
    }
}

/**
 * @param array<string, mixed> $payload
 */
function simPublish(MqttClient $client, string $topic, array $payload, int $qos): void
{
    $client->publish($topic, (string) json_encode($payload, JSON_THROW_ON_ERROR), $qos, false);
}

/**
 * Decide whether the simulated machine accepts a command, mirroring the real
 * firmware rules the shared contract documents.
 *
 * @param array<string, mixed> $command
 *
 * @return array{accepted: bool, reason: int, message: string}
 */
function simEvaluateCommand(array $command, ?float &$targetTemperature, ?int &$motorSpeed, ?bool &$motorState, ?string &$status): array
{
    $type = $command['type'] ?? null;
    if (!is_string($type) || '' === $type) {
        return ['accepted' => false, 'reason' => SIM_ACK_UNSUPPORTED, 'message' => 'missing command type'];
    }

    $expiresAt = $command['expiresAt'] ?? null;
    if (is_string($expiresAt)) {
        try {
            // A command whose expiry already passed must not be executed.
            if (new DateTimeImmutable($expiresAt) < new DateTimeImmutable()) {
                return ['accepted' => false, 'reason' => SIM_ACK_EXPIRED, 'message' => 'command expired before it was handled'];
            }
        } catch (Exception) {
            return ['accepted' => false, 'reason' => SIM_ACK_INVALID_VALUE, 'message' => 'unparseable expiresAt'];
        }
    }

    if (in_array($type, SIM_COMMANDS_WITHOUT_VALUE, true)) {
        // start/resume spin the motor; pause/stop halt it.
        $motorState = in_array($type, ['start', 'resume'], true);

        return ['accepted' => true, 'reason' => SIM_ACK_ACCEPTED, 'message' => $type.' accepted'];
    }

    $value = $command['value'] ?? null;
    if (!is_int($value) && !is_float($value)) {
        return ['accepted' => false, 'reason' => SIM_ACK_INVALID_VALUE, 'message' => sprintf('%s requires a numeric value', $type)];
    }
    $value = (float) $value;

    switch ($type) {
        case 'setTargetTemperature':
            if ($value < SIM_TEMPERATURE_MIN || $value > SIM_TEMPERATURE_MAX) {
                return ['accepted' => false, 'reason' => SIM_ACK_INVALID_VALUE, 'message' => 'target temperature must be 20-260 C'];
            }
            $targetTemperature = $value;
            $status = 'heating';

            return ['accepted' => true, 'reason' => SIM_ACK_ACCEPTED, 'message' => 'target temperature accepted'];

        case 'setMotorSpeed':
            // 100 % = 2500 steps/s. The firmware rejects 0 %; stop/pause exist for that.
            if ($value < 1.0) {
                return ['accepted' => false, 'reason' => SIM_ACK_INVALID_VALUE, 'message' => '0 % is rejected by the firmware; use stop or pause'];
            }
            if ($value > 100.0) {
                return ['accepted' => false, 'reason' => SIM_ACK_INVALID_VALUE, 'message' => 'motor speed must be 0-100 percent'];
            }
            $motorSpeed = (int) round($value);
            $motorState = true;

            return ['accepted' => true, 'reason' => SIM_ACK_ACCEPTED, 'message' => 'motor speed accepted'];

        case 'setFan':
            // Documented hardware limit: the Mega does not drive a fan.
            return ['accepted' => false, 'reason' => SIM_ACK_UNSUPPORTED, 'message' => 'setFan is not supported by the hardware'];

        default:
            return ['accepted' => false, 'reason' => SIM_ACK_UNSUPPORTED, 'message' => sprintf('unknown command %s', $type)];
    }
}

/** @var list<string> $argv */
$argv = $_SERVER['argv'] ?? [];
$options = simParseOptions($argv);

$machine = $options['machine'] ?? '';
if (!preg_match('/^[a-z0-9][a-z0-9\-_]{1,63}$/', $machine)) {
    fwrite(STDERR, "usage: php bin/device-simulator.php --machine=<Machine.identifier> [--host=127.0.0.1] [--port=1883] [--prefix=3awedlou] [--interval=2] [--count=0]\n");
    exit(2);
}

$host = $options['host'] ?? '127.0.0.1';
simAssertLoopback($host);

$port = (int) ($options['port'] ?? '1883');
$prefix = $options['prefix'] ?? '3awedlou';
$interval = (float) ($options['interval'] ?? '2');
$count = (int) ($options['count'] ?? '0');

if ($interval < 0.1) {
    fwrite(STDERR, "--interval must be at least 0.1 seconds.\n");
    exit(2);
}
if ($count < 0) {
    fwrite(STDERR, "--count must be 0 (unbounded) or positive.\n");
    exit(2);
}

$password = getenv('MQTT_DEVICE_PASSWORD');
if (!is_string($password) || '' === $password) {
    $password = getenv('MQTT_PASSWORD');
}
if (!is_string($password) || '' === $password) {
    fwrite(STDERR, "Set MQTT_DEVICE_PASSWORD (the broker password of this machine's user) before running the simulator.\n");
    exit(2);
}

$base = sprintf('%s/machines/%s', $prefix, $machine);
$telemetryTopic = $base.'/telemetry';
$statusTopic = $base.'/status';
$eventsTopic = $base.'/events';
$commandsTopic = $base.'/commands';

$qos = 1;

$targetTemperature = 245.0;
$temperature = 24.0;
$heaterState = true;
$motorState = false;
$motorSpeed = 0;
$status = 'heating';

echo "=== 3awedlou DEVICE SIMULATOR — SIMULATED DATA, NOT A REAL MACHINE ===\n";
echo sprintf("machine=%s broker=%s:%d prefix=%s interval=%.1fs count=%s\n", $machine, $host, $port, $prefix, $interval, 0 === $count ? 'unbounded' : (string) $count);
echo "Press Ctrl+C to stop. Every telemetry sample is tagged extra.simulated=true.\n";

$settings = (new ConnectionSettings())
    ->setConnectTimeout(10)
    ->setSocketTimeout(5)
    ->setResendTimeout(5)
    ->setKeepAliveInterval(10)
    ->setUsername($machine)
    ->setPassword($password)
    // Last Will: an abrupt disconnect makes the backend derive `offline` at once.
    ->setLastWillTopic($statusTopic)
    ->setLastWillMessage('{"online":false}')
    ->setLastWillQualityOfService($qos)
    ->setRetainLastWill(false);

$client = new MqttClient(
    $host,
    $port,
    sprintf('3awedlou-sim-%s-%s', $machine, bin2hex(random_bytes(3))),
    MqttClient::MQTT_3_1_1,
    null,
    null,
);

try {
    $client->connect($settings, true);
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("Could not connect to the broker at %s:%d (%s).\n", $host, $port, $exception::class));
    exit(1);
}

echo "Connected. Publishing status online=true.\n";
simPublish($client, $statusTopic, ['online' => true], $qos);

$client->subscribe(
    $commandsTopic,
    static function (string $topic, string $message, bool $retained) use ($client, $eventsTopic, $qos, &$targetTemperature, &$motorSpeed, &$motorState, &$status): void {
        echo sprintf("COMMAND received%s: %s\n", $retained ? ' (retained — should never happen)' : '', $message);
        if ($retained) {
            // A retained command would replay on every reconnect: the backend
            // never retains, so this only surfaces a broker misconfiguration.
            echo "WARNING: commands must never be retained; ignoring the replayed message.\n";

            return;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($message, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            echo "Ignoring a command that is not JSON.\n";

            return;
        }

        if (!is_array($decoded)) {
            echo "Ignoring a command that is not a JSON object.\n";

            return;
        }

        /** @var array<string, mixed> $command */
        $command = $decoded;
        $commandId = $command['commandId'] ?? null;
        if (!is_string($commandId) || '' === $commandId) {
            echo "Ignoring a command without a commandId (nothing to acknowledge).\n";

            return;
        }

        $verdict = simEvaluateCommand($command, $targetTemperature, $motorSpeed, $motorState, $status);
        echo sprintf(
            "  -> %s (%s)\n",
            $verdict['accepted'] ? 'ACCEPTED' : 'REJECTED',
            $verdict['message'],
        );

        simPublish($client, $eventsTopic, [
            'type' => 'command_ack',
            'commandId' => $commandId,
            'accepted' => $verdict['accepted'],
            'reason' => $verdict['reason'],
        ], $qos);
    },
    $qos,
);

$published = 0;
$stopRequested = false;
$lastPublishAt = 0.0;

$onLoop = static function (MqttClient $mqtt, float $elapsedTime) use (
    &$published,
    &$stopRequested,
    &$lastPublishAt,
    $interval,
    $count,
    $qos,
    $telemetryTopic,
    $machine,
    &$temperature,
    &$targetTemperature,
    &$heaterState,
    &$motorState,
    &$motorSpeed,
    &$status,
): void {
    if ($elapsedTime - $lastPublishAt < $interval) {
        return;
    }
    $lastPublishAt = $elapsedTime;

    // Simple thermal model: the heater pulls temperature toward the target.
    $delta = $targetTemperature - $temperature;
    $temperature = max(20.0, min(300.0, $temperature + ($delta * 0.15) + (random_int(-10, 10) / 100)));

    if ($temperature >= $targetTemperature - 1.0) {
        $status = $motorState ? 'extruding' : 'heating';
    }

    $sample = [
        'temperature' => round($temperature, 2),
        'targetTemperature' => round($targetTemperature, 2),
        'heaterState' => $heaterState,
        'motorState' => $motorState,
        'motorSpeed' => $motorSpeed,
        'recordedAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
        'status' => $status,
        // Simulation marker: this row never came from hardware.
        'extra' => ['simulated' => true, 'source' => 'bin/device-simulator.php'],
    ];

    simPublish($mqtt, $telemetryTopic, $sample, $qos);
    ++$published;

    echo sprintf(
        "telemetry #%d  machine=%s  temp=%.2fC target=%.2fC motorSpeed=%d%% status=%s (SIMULATED)\n",
        $published,
        $machine,
        $sample['temperature'],
        $sample['targetTemperature'],
        $motorSpeed,
        $status,
    );

    if ($count > 0 && $published >= $count) {
        $stopRequested = true;
        $mqtt->interrupt();
    }
};

$client->registerLoopEventHandler($onLoop);

try {
    $client->loop(true, false);
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("Simulator loop stopped (%s).\n", $exception::class));
} finally {
    $client->unregisterLoopEventHandler($onLoop);

    try {
        if ($client->isConnected()) {
            // Graceful offline instead of relying on the Last Will.
            simPublish($client, $statusTopic, ['online' => false], $qos);
            $client->disconnect();
        }
    } catch (Throwable) {
        // The socket is already gone; the Last Will covers the status.
    }
}

echo sprintf("Simulator stopped after %d simulated telemetry sample(s).\n", $published);
exit(0);
