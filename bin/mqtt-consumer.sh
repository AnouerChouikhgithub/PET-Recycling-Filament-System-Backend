#!/usr/bin/env bash
#
# MQTT consumer supervisor (Linux/macOS). Same behaviour as
# bin/mqtt-consumer.ps1: restart `app:mqtt:consume` after ANY exit, recycle the
# worker every 24 h, and append every run to a DATED log.
#
#   bin/mqtt-consumer.sh
#   bin/mqtt-consumer.sh --memory-limit=256M     # extra args go to the consumer
#
# Logs: var/log/mqtt-consumer-YYYYMMDD.log (one file per day).
# Ctrl+C stops the supervisor and the consumer.

set -u

backend_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$backend_root" || exit 1

log_dir="$backend_root/var/log"
mkdir -p "$log_dir"

echo "MQTT consumer supervisor started in $backend_root"
echo "Logs: $log_dir/mqtt-consumer-YYYYMMDD.log"
echo "Press Ctrl+C to stop the supervisor and the consumer."

trap 'echo "Stopping supervisor."; exit 0' INT TERM

while true; do
    log="$log_dir/mqtt-consumer-$(date +%Y%m%d).log"
    {
        echo "[$(date -u +%Y-%m-%dT%H:%M:%SZ)] starting: php bin/console app:mqtt:consume --max-runtime=86400"
    } >>"$log"

    php bin/console app:mqtt:consume --max-runtime=86400 "$@" >>"$log" 2>&1
    exit_code=$?

    line="[$(date -u +%Y-%m-%dT%H:%M:%SZ)] consumer exited (code $exit_code); restarting in 3s"
    echo "$line" >>"$log"
    echo "$line"

    sleep 3
done
