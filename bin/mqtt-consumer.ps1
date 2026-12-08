# MQTT consumer supervisor for local development (Windows).
#
#   powershell -NoProfile -ExecutionPolicy Bypass -File bin/mqtt-consumer.ps1
#
# The consumer is bounded on purpose (--max-runtime recycles the worker, and a
# fatal error / memory high-water exits non-zero). Without a supervisor that
# means the machine goes offline once the run ends. This loop restarts it
# after ANY exit, with a short pause, for as long as the script itself runs.
# Ctrl+C (or stopping this process) ends both.
#
# Every run appends to a DATED log under var/log/ (one file per day):
#   var/log/mqtt-consumer-YYYYMMDD.log
# so one noisy day cannot hide the rest of the history.

$ErrorActionPreference = 'Continue'

# Run from the backend root, wherever the script is invoked from.
$backendRoot = Split-Path -Parent $PSScriptRoot
Set-Location $backendRoot

$logDir = Join-Path $backendRoot 'var/log'
New-Item -ItemType Directory -Force -Path $logDir | Out-Null

Write-Host ("MQTT consumer supervisor started in {0}" -f $backendRoot)
Write-Host ("Logs: {0}\\mqtt-consumer-YYYYMMDD.log" -f $logDir)
Write-Host 'Press Ctrl+C to stop the supervisor and the consumer.'

while ($true) {
    # Re-computed every loop so a run that crosses midnight starts a new file.
    $log = Join-Path $logDir ("mqtt-consumer-{0}.log" -f (Get-Date -Format 'yyyyMMdd'))
    $startedAt = Get-Date -Format 'o'

    Add-Content -Path $log -Value ("[{0}] starting: php bin/console app:mqtt:consume --max-runtime=86400" -f $startedAt)
    php bin/console app:mqtt:consume --max-runtime=86400 --memory-limit=256M *>> $log
    $exitCode = $LASTEXITCODE

    $line = ("[{0}] consumer exited (code {1}); restarting in 3s" -f (Get-Date -Format 'o'), $exitCode)
    Add-Content -Path $log -Value $line
    Write-Host $line

    Start-Sleep -Seconds 3
}
