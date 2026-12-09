# Proposal: dead-man switch for the heater

Status: **PROPOSED — NOT IMPLEMENTED.** No code, no migration and no config
change in this sprint. This page is the design to review before any work starts.

## The risk

The operator starts heating and then leaves, loses the network, or the phone
closes. The heater keeps regulating to the setpoint with nobody watching. The
firmware already stops on its own safety faults (sensor fault, over-temperature,
no-rise, thermal runaway, watchdog). It has no timer for "still heating, nobody
confirmed for N minutes".

## What "dead-man" means here

> The heater stops by itself after N minutes without an operator confirmation.

N is a deployment value, default 30 minutes. A confirmation is an explicit
action from a logged-in owner: "I am still here". Any other event (a new
setpoint, a fan change) is **not** a confirmation, so an operator cannot extend
the timer by accident.

## Where the timer must live

Two options:

1. **Backend timer (simple, but not safe on its own).**
   A scheduler sends `stop` when the deadline passes. If the backend, the
   broker or the Wi-Fi is down, no `stop` is sent and the heater keeps running.
   This is exactly the failure the dead-man must survive.

2. **Firmware heartbeat (recommended).**
   The firmware starts a timer when it accepts `start`. Every backend heartbeat
   (`{prefix}/machines/{id}/heartbeat`, or a new `heartbeat` command) resets it.
   With no heartbeat for N minutes the firmware cuts the heater and latches a
   new fault code. The backend also tracks the same deadline so the UI can warn
   before the cutoff.
   * The stop happens on the machine, so a lost network fails safe.
   * The firmware change is small: one millis() check in the control loop and
     one new fault code (proposal: 7, `DEADMAN`).
   * `MAX_HEATER_DUTY`, `RUNAWAY_MARGIN_C`, `RUNAWAY_SEC`,
     `OVERTEMP_FAULT_C` and `TARGET_MAX_C` stay unchanged.

## Backend behaviour (phase 2, after the firmware change)

- New endpoint `POST /api/machines/{id}/heartbeat` (owner only, no body) records
  `lastOperatorConfirmationAt` on the machine and publishes the heartbeat.
- The confirmation is refused unless the machine is online, idle/heating, and
  no fault is latched — the same preconditions as `heaterOn: true` today.
- `GET /api/machines/{id}` and the dashboard expose
  `deadman: {enabled, timeoutMinutes, lastConfirmationAt, stopsAt}`. `stopsAt`
  is null when the heater is off.
- The timeout is one server-side value (`MACHINE_DEADMAN_MINUTES`, default 30)
  and it can only be TIGHTENED by `MACHINE_DEADMAN_MAX_MINUTES`, never widened
  past the firmware value.
- An automatic stop is audited like every other command, with the command
  source recorded (`operator` or `deadman`), and the saved `heaterOn` intent is
  cleared.

## Failure modes to test before shipping

| Case | Expected |
|---|---|
| Backend down while heating | firmware stops at N minutes, fault 7 latched |
| Broker down, backend up | same: the heartbeat never reaches the device |
| Operator confirms at N-1 min | timer restarts, no stop |
| Operator confirms after the stop | refused until the fault is cleared |
| Clock drift between backend and device | firmware timer is monotonic (`millis()`), so only the device clock matters |
| N changed in config | next accepted `start` uses the new value; a running timer is not shortened retroactively |

## Why it is not in this sprint

- It needs a firmware change, and the bench machine is not reachable in this
  sprint; a heartbeat that has never been flashed cannot be tested.
- It adds a new fault code that the web and mobile UIs must render; that is a
  contract change and needs its own sprint and PR.
- The safety limits stay untouched until the firmware timer exists, because a
  backend-only timer gives a false sense of protection.

## Open questions

1. Should a paused session (motor paused, heater still regulating) count as
   "heating" for the timer? Proposal: yes, the heater is still on.
2. Should the warning appear in the UI at 80 % of the timeout? Proposal: yes,
   one banner, no sound.
3. Is 30 minutes the right default for PET at 245 °C? This needs the thermal
   data, not a guess.
