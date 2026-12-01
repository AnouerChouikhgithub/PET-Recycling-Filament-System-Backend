<#
.SYNOPSIS
    Windows firewall rule for LAN access to the 3awedlou DEV MQTT broker.
    PREPARED ONLY — do not run this unless you are doing a LAN device test.

.DESCRIPTION
    Opens inbound TCP 1883 for the DEV Mosquitto container, and nothing else:

      * profile  Private only  — the network must be marked Private. A Public
        (cafe/hotel) network is never opened, even if this script is run there.
      * remote   LocalSubnet   — only hosts on the same subnet, never the
        internet. No port forwarding, ever.
      * one named rule, so -Disable removes exactly what -Enable created.

    The broker itself must be published on the LAN IP by compose.mqtt.lan.yaml;
    this rule only permits the traffic.

    RISK: 1883 is PLAINTEXT MQTT. Broker credentials travel unencrypted, so
    anyone on this LAN who can capture traffic could take them over and publish
    machine commands. Keep the window short, then run -Disable.

.PARAMETER Enable
    Create (or refresh) the inbound rule.

.PARAMETER Disable
    Remove the rule and report the resulting state.

.EXAMPLE
    .\bin\mqtt-lan-firewall.ps1 -Enable
.EXAMPLE
    .\bin\mqtt-lan-firewall.ps1 -Disable
#>
[CmdletBinding(DefaultParameterSetName = 'Status')]
param(
    [Parameter(ParameterSetName = 'Enable')]
    [switch] $Enable,

    [Parameter(ParameterSetName = 'Disable')]
    [switch] $Disable
)

$ErrorActionPreference = 'Stop'

$ruleName = '3awedlou DEV MQTT 1883 (Private, LocalSubnet)'

function Show-Status {
    $rules = @(Get-NetFirewallRule -DisplayName $ruleName -ErrorAction SilentlyContinue)
    if ($rules.Count -eq 0) {
        Write-Host "[OFF] no rule named '$ruleName' exists."
        return
    }
    foreach ($rule in $rules) {
        $port = Get-NetFirewallPortFilter -AssociatedNetFirewallRule $rule
        $addr = Get-NetFirewallAddressFilter -AssociatedNetFirewallRule $rule
        Write-Host ("[ON ] {0} | enabled={1} | profile={2} | dir={3} | action={4} | proto={5} | port={6} | remote={7}" -f `
            $rule.DisplayName, $rule.Enabled, $rule.Profile, $rule.Direction, $rule.Action, $port.Protocol, $port.LocalPort, ($addr.RemoteAddress -join ','))
    }
}

if ($Disable) {
    $existing = @(Get-NetFirewallRule -DisplayName $ruleName -ErrorAction SilentlyContinue)
    if ($existing.Count -eq 0) {
        Write-Host "[OFF] nothing to remove."
        exit 0
    }
    foreach ($rule in $existing) { Remove-NetFirewallRule -Name $rule.Name }
    Write-Host "[OFF] removed. The broker is loopback-only again once you also restart compose without compose.mqtt.lan.yaml."
    exit 0
}

if (-not $Enable) {
    Show-Status
    Write-Host ""
    Write-Host "Prepared only. Enable with: .\bin\mqtt-lan-firewall.ps1 -Enable   (needs an elevated shell)"
    exit 0
}

# --- Enable -----------------------------------------------------------------
if (-not (Get-NetConnectionProfile -ErrorAction SilentlyContinue | Where-Object { $_.NetworkCategory -eq 'Private' })) {
    throw 'No network connection is marked Private. Set the current network to Private in Windows settings first — a Public network is never opened.'
}

$existing = @(Get-NetFirewallRule -DisplayName $ruleName -ErrorAction SilentlyContinue)
foreach ($rule in $existing) { Remove-NetFirewallRule -Name $rule.Name }

New-NetFirewallRule `
    -DisplayName $ruleName `
    -Description 'TEMPORARY dev access to the plaintext 3awedlou MQTT broker. Remove with bin/mqtt-lan-firewall.ps1 -Disable.' `
    -Direction Inbound `
    -Action Allow `
    -Protocol TCP `
    -LocalPort 1883 `
    -Profile Private `
    -RemoteAddress LocalSubnet | Out-Null

Show-Status
Write-Host ""
Write-Host "REMINDER: 1883 is plaintext MQTT. Anyone on this LAN can read credentials."
Write-Host "When the test is done: .\bin\mqtt-lan-firewall.ps1 -Disable"
