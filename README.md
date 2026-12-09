# 3awedlou — Backend (Symfony API)

Shared backend for the **3awedlou** plastic-recycling machine ecosystem. It
serves the React web app and the React Native / Expo mobile app — one API, one
JWT scheme, one contract (this README is that contract).

Repository map and the honest state of every part:
[https://github.com/AnouerChouikhgithub/pet-recycling-filament-system/blob/main/docs/PROJECT-OVERVIEW.md](https://github.com/AnouerChouikhgithub/pet-recycling-filament-system/blob/main/docs/PROJECT-OVERVIEW.md).

```text
             ┌─────────────────┐
             │ React Web App   │
             └────────┬────────┘
                      │  REST + JWT (HTTPS)
                      ▼
             ┌─────────────────┐
             │  Symfony API    │  this repository
             └────────┬────────┘
                      │
        ┌────────────┼──────────────┐
        ▼            ▼              ▼
   PostgreSQL     MQTT / IoT      Realtime seam
   (Doctrine)     (prepared)      (logging only)
                      │
                      ▼
                   ESP32 ── Arduino Mega ── 3awedlou machine
```

**Scope:** authentication, machine/telemetry/session domain, read API,
telemetry **ingestion**, guarded machine **commands** (MQTT-ready), offline
detection, a read-only **AI assistant**, and a realtime fan-out seam.

## Status

`Implemented` = code plus a passing automated test in this repository.
`Prepared` = code exists but is only exercised by fakes/mocks, or its transport
has never run live. `Future` = not implemented.

| Area | State | Evidence / limit |
|---|---|---|
| Auth (register, login, refresh, logout) | Implemented | `tests/Api/AuthApiTest.php`, `RefreshTokenFlowTest.php` |
| Machines, dashboard, telemetry reads, sessions, production, recycling | Implemented | `tests/Api/MachineApiTest.php`, `SecurityIsolationTest.php` |
| Telemetry ingestion (`TelemetryProcessor`, HTTP) | Implemented | `tests/Api/IotApiTest.php`, `MachineApiTest.php` |
| Guarded machine commands + audit trail | Implemented | `tests/Api/OwnershipAndAuditTest.php`, `MachineApiTest.php` |
| AI assistant (read-only, 5 tools) | Prepared | Functionally tested with a scripted stub (`tests/Agent/*`); **no live Anthropic call has ever run** |
| MQTT publisher and consumer | Implemented | Live against local Mosquitto (v2.1.2): telemetry/status/ack consumed into PostgreSQL; `tests/IoT/MqttBrokerIntegrationTest.php` passes with a real broker |
| Local Mosquitto broker + per-device ACL | Implemented (dev) | ACL verified live per operation (see "ACL proof"); plaintext loopback only |
| Device acknowledgement of commands | Implemented | Live: `command_ack` (accepted + rejected) matched to the audit row by command id and machine |
| Device simulator (no hardware) | Implemented | `bin/device-simulator.php` — loopback-only, telemetry/status/`command_ack`, every sample tagged `extra.simulated` |
| Device-originated events | Prepared | Validated + logged, no side effects |
| Health endpoint | Implemented | `tests/Api/HealthApiTest.php`, `HealthControllerTest.php` — public, DB-liveness only, no host/schema/driver detail |
| Production packaging (image, compose, Caddy, TLS broker) | Prepared | `Dockerfile`, `compose.prod.yaml`, `deploy/` — **never built or started**; see Deployment |
| Per-fan controls (`setFanA`/`setFanB`, `fanLinked`, applied A/B, acks) | Implemented | `tests/IoT/ControlsV2Test.php`, `FanTelemetryTest.php`, `TelemetryFanChannelsTest.php`; migrations `Version20261208120000`/`150000`/`160000` applied to `db_3awedlou` on 2026-12-08 |
| Demo fixtures cannot touch the real database | Implemented | `tests/Console/FixtureCommandGuardTest.php` (aborts before the purge) and `tests/DataFixtures/FixtureDatabaseGuardTest.php`; loading refuses any database whose name does not end with `_demo` |
| `db_3awedlou` holds no demo rows | Done 2026-12-08 | 11 fixture rows removed in one transaction (4 sessions, 4 recycling, 3 batches); telemetry 16 817, audit 95 and 4 users untouched; dump `db_3awedlou-20261208.sql` in the owner's archive |
| Realtime push transport | Future | `RealtimeBroadcaster` logs only; clients poll honestly every 10 s |
| ESP32 firmware, TLS broker, deployment | Future | Not in this repository |

## Requirements

| Tool | Version | Notes |
|---|---|---|
| PHP | **8.3+** | extensions: `pdo_pgsql`, `sodium`, `openssl`, `mbstring` |
| Composer | 2.10 | |
| Symfony | **7.4 LTS** | pinned as `symfony/*: 7.4.*` |
| PostgreSQL | **17** | any ≥ 14 works; tests use a separate `db_3awedlou_test` schema |
| Docker | optional (dev) | dev database and Mosquitto broker; the prepared production image (`php:8.4-fpm-alpine` + Caddy) has never been built here |

## Fresh-clone setup

```bash
cp .env.example .env          # .env is git-ignored; it has never been tracked since cleanup
composer install              # runs cache:clear only (no assets: this is a JSON API)
```

Generate a LOCAL development key pair (git-ignored under `config/jwt/`):

```bash
php bin/console lexik:jwt:generate-keypair
```

Generate the separate TEST key pair once. Tests sign only with these keys;
`tests/bootstrap.php` refuses to run if they are missing (also git-ignored):

```bash
APP_ENV=test php bin/console lexik:jwt:generate-keypair --overwrite
```

The passphrase in `.env.test` is intentionally public and only protects the
throwaway test pair. It must never be reused for the real pair.

Start PostgreSQL and apply migrations:

```bash
docker compose up -d                        # postgres:17 on 127.0.0.1:5432
composer db:setup                           # create + migrate dev AND test databases
php bin/console doctrine:fixtures:load      # demo data, db_3awedlou_demo only (see below)
```

**If 5432 is already taken** (another project's database on this machine), a
git-ignored `compose.local.yaml` re-publishes ONLY the host port of this
database on loopback:

```bash
docker compose -f compose.yaml -f compose.local.yaml up -d   # 127.0.0.1:5544
# and point DATABASE_URL at that port in .env.local
```

`compose.local.yaml` and `compose.mqtt.lan.yaml` are local overrides and are
git-ignored on purpose; the tracked compose files stay loopback-only.

Run the API:

```bash
symfony serve -d
# or: php -S 0.0.0.0:8000 -t public
```

API base URL: `http://127.0.0.1:8000/api`. Bind `0.0.0.0` when a phone on the
LAN must reach it.

### The `symfony serve` DATABASE_URL trap

`symfony serve` can inject its own `DATABASE_URL` and point the app at a second
PostgreSQL container. `bash bin/dev-check` / `.\bin\dev-check.ps1` prints the
database the app actually resolves, warns about multiple postgres containers and
exits non-zero on pending migrations, mapping drift or missing JWT keys.

### Demo fixtures live in their own database

Demo rows load into `db_3awedlou_demo` only. `db_3awedlou` holds the real
machine's telemetry, command audit and logins, so `AppFixtures::assertFixtureDatabase()`
refuses it with a clear error; `db_3awedlou_test` is refused too, because the
test suite rebuilds it.

```bash
docker exec 3awedlou-postgres psql -U postgres -c "CREATE DATABASE db_3awedlou_demo;"
# point DATABASE_URL at /db_3awedlou_demo (your local host and port), then:
php bin/console doctrine:migrations:migrate --no-interaction
DEV_FIXTURE_PASSWORD='<choose one>' php bin/console doctrine:fixtures:load --no-interaction
```

The load creates 2 accounts, 3 simulator machines (`sim-001` to `sim-003`),
telemetry samples, sessions, filament batches and recycling records. The account
password comes from `DEV_FIXTURE_PASSWORD` (process environment or `.env.local`,
never committed). An empty value aborts the load, so no password lives in this
repository.

Point `DATABASE_URL` at `db_3awedlou_demo` only while you want demo data. The
real database needs no fixtures at all.

## Environment variables

Tracked templates hold placeholders only. Real values belong in `.env` /
`.env.local` (both git-ignored) or the process environment.

| Variable | Required | Default | Meaning |
|---|---|---|---|
| `APP_ENV` | no | `dev` | `dev` \| `prod` \| `test` |
| `APP_SECRET` | yes | — | framework secret (`php bin/console secret:generate`) |
| `APP_SHARE_DIR` | no | `var/share` | shared directory for framework files |
| `DATABASE_URL` | yes | local PostgreSQL DSN | dev/test database |
| `JWT_SECRET_KEY` / `JWT_PUBLIC_KEY` | yes | `config/jwt/*.pem` | RS256 key paths (git-ignored) |
| `JWT_PASSPHRASE` | no | empty in dev | key passphrase |
| `CORS_ALLOW_ORIGIN` | no | localhost regex | allowed browser origins |
| `AUTH_REGISTER_ENABLED` | no | `true` | `false` closes open registration |
| `MACHINE_OFFLINE_AFTER_MINUTES` | no | `1` | derived-offline threshold in minutes (60 s; bench telemetry is every 2 s) |
| `COMMAND_HEATER_MAX_C` | no | `260` | backend heater safety cap (°C) |
| `COMMAND_MOTOR_MAX` | no | `100` | backend motor cap (%) |
| `COMMAND_FAN_MAX` | no | `100` | backend fan cap (%) |
| `AGENT_ENABLED` | no | `false` | `false` = every `/api/agent` route answers 404 `AGENT_DISABLED` |
| `ANTHROPIC_API_KEY` | only for live answers | — | **secret**; `.env.local`/process env only |
| `AGENT_MODEL` | no | `claude-sonnet-4-5` | model name from env, never hard-coded |
| `AGENT_BASE_URL` | no | empty | provider/proxy override; must be **https** (plain http only for loopback or `APP_ENV=test`); redirects are refused |
| `AGENT_MAX_TOKENS` | no | `1024` | per model response |
| `AGENT_MAX_TOOL_ROUNDS` | no | `4` | model rounds per turn (one response = one round) |
| `AGENT_CONTEXT_MESSAGES` | no | `12` | transcript window |
| `AGENT_RATE_LIMIT_MESSAGES` | no | `20` | messages per window per user |
| `AGENT_RATE_LIMIT_INTERVAL_SEC` | no | `300` | window length |
| `AGENT_DAILY_TOKEN_CAP` | no | `200000` | per user per UTC day |
| `AGENT_MSG_MAX_CHARS` | no | `4000` | message length |
| `AGENT_CONNECT_TIMEOUT_SEC` / `AGENT_REQUEST_TIMEOUT_SEC` | no | `5` / `30` | provider timeouts |
| `AGENT_TURN_DEADLINE_SEC` | no | `45` | whole-turn budget, checked before every model call; expiry returns the fallback answer and settles the reservation |
| `TRUSTED_PROXIES` | no | empty | comma-separated proxy IPs/CIDRs allowed to supply forwarded headers; empty = trust none |
| `MQTT_ENABLED` | no | `false` | `true` = real broker publisher |
| `MQTT_HOST` / `MQTT_PORT` | no | `localhost` / `1883` | broker address |
| `MQTT_USERNAME` / `MQTT_PASSWORD` | for a live broker | — | **credentials; `.env.local` only** |
| `MQTT_CLIENT_ID` | no | `3awedlou-backend` | prefix; a random suffix is appended per connection |
| `MQTT_TLS` | no | `false` | deployment must use TLS (8883) |
| `MQTT_PREFIX` | no | `3awedlou` | topic prefix, must match the broker ACL |
| `MQTT_QOS` | no | `1` | outbound QoS and inbound subscription |
| `MQTT_COMMAND_TTL_SECONDS` | no | `30` | command `expiresAt` |
| `MQTT_MAX_PAYLOAD_BYTES` | no | `4096` | inbound payload cap |
| `MQTT_TELEMETRY_MAX_PER_SECOND` | no | `2` | per-machine telemetry budget |
| `MQTT_CONSUMER_MAX_MESSAGES` | no | `10000` | `app:mqtt:consume` exits cleanly after this many received messages |
| `AGENT_RETENTION_DAYS` | no | `30` | purge agent conversations inactive for this many days (UTC) |
| `AGENT_SOFT_DELETE_GRACE_DAYS` | no | `7` | hard-delete a user-soft-deleted conversation after this grace period |

Frontends never receive secrets: web uses `VITE_*`, mobile uses `EXPO_PUBLIC_*`.

## API contract

Base URL `http://127.0.0.1:8000/api` (dev). Mobile on a physical device uses
the developer machine's LAN IP.

### Envelope and errors

```json
{ "success": true, "data": { }, "meta": { "count": 2 } }
```

```json
{
  "success": false,
  "error": {
    "code": "MACHINE_NOT_FOUND",
    "message": "Machine not found.",
    "details": { "field": ["message"] }
  }
}
```

`details` appears only on validation errors. Error codes: `UNAUTHORIZED`,
`INVALID_CREDENTIALS`, `INVALID_TOKEN`, `TOKEN_EXPIRED`, `TOKEN_NOT_FOUND`,
`FORBIDDEN`, `MACHINE_NOT_FOUND`, `VALIDATION_FAILED`, `BAD_REQUEST`, `NOT_FOUND`,
`INTERNAL_ERROR`, `MQTT_UNAVAILABLE` (503), `AGENT_DISABLED` (404),
`AGENT_NOT_FOUND` (404), `AGENT_RATE_LIMITED` (429), `AGENT_DAILY_TOKEN_CAP`
(429), `AGENT_LLM_UNAVAILABLE` (503). Internal 500 details are never exposed.

### Authentication and roles

User routes take `Authorization: Bearer <JWT>` (RS256, 1 h TTL). Telemetry
ingest takes a per-machine `X-Device-Token`; a user JWT is rejected there.
Machine REST routes allow the owner or `ROLE_ADMIN`; the agent is **owner-only**
with no admin bypass. Whether admins may command machines is an open policy
decision.

### Routes

| Method | Path | Auth | Ownership / role | Rate limit |
|---|---|---|---|---|
| GET | `/api/health` | public | — | 120 / min per IP |
| POST | `/api/auth/register` | public | — | 3 / 10 min per IP |
| POST | `/api/auth/login` | public | — | 5 / 5 min per IP (unlimited in dev/test) |
| POST | `/api/auth/token/refresh` | refresh token | token owner | 30 / 5 min per IP |
| POST | `/api/auth/logout` | JWT + refresh token | caller's token only | — |
| GET | `/api/me` | JWT | self | — |
| GET | `/api/machines` | JWT | owner or admin | — |
| GET | `/api/machines/{id}` | JWT | owner or admin | — |
| GET | `/api/machines/{id}/status` | JWT | owner or admin | — |
| GET | `/api/machines/{id}/dashboard` | JWT | owner or admin | — |
| GET | `/api/machines/{id}/telemetry` | JWT | owner or admin | — |
| POST | `/api/machines/{id}/telemetry` | device token | token bound to that machine | — |
| GET | `/api/machines/{id}/sessions` | JWT | owner or admin | — |
| GET | `/api/machines/{id}/production` | JWT | owner or admin | — |
| GET | `/api/machines/{id}/recycling` | JWT | owner or admin | — |
| GET | `/api/machines/{id}/controls` | JWT | owner or admin | — |
| PUT | `/api/machines/{id}/controls` | JWT | **owner only** | — |

`PUT /controls` accepts `fanLinked`, `fanPercent`, `fanAPercent`, `fanBPercent`,
`targetTemperatureC`, `motorSpeed` and `fanOn`/`motorOn`/`heaterOn`, persists the
desired state **and** dispatches the matching commands through the normal
guard → audit → MQTT pipeline. **Apply sends the value only:**

| What the request carries | What is dispatched |
|---|---|
| `targetTemperatureC` | `setTargetTemperature` only — **never** `start` |
| `motorSpeed` | `setMotorSpeed` only — a speed never resumes a paused session |
| `fanLinked: true` | one `setFan <percent>` |
| `fanLinked: false` | `setFanA <percent>` and `setFanB <percent>` |
| `heaterOn: true` | `setTargetTemperature` + `start`; **422** with a plain sentence unless a target is saved, the machine is online, its telemetry is under 10 s old and no fault is latched (there is no silent 245 °C default) |
| `heaterOn: false` | `stop` (heating and motor off) |
| `motorOn: false` | `pause` |
| `motorOn: true` | `setMotorSpeed` first, then `resume` when the machine is paused |

The response separates the three truths: `dispatch` (what happened to this
request's commands, including a `message` that says why nothing was sent),
`applied` (the last telemetry values the machine reported, including
`fanAPercent`/`fanBPercent`) and `acks` (the device's `command_ack` per command
type, with `reason`/`reasonText`). A plan that maps to nothing answers 200 with
`dispatch.state = unchanged` **and an explicit sentence** — never a silent
success. Saving while the machine is offline stores the intent and publishes
nothing (`dispatch.state = offline`).

Two automatic safety rules keep the saved state honest:

- When the machine is online and idle, its telemetry is under 10 s old and the
  reported target differs from the saved one by 1 °C or more, the backend
  re-sends `setTargetTemperature` **only** (never `start`), at most once per 5
  minutes. The attempt is a normal audit row.
- The saved `heaterOn` intent is cleared when the machine reports `idle`, a
  fault code, or a report after the offline window (a restart or a reconnect).
| POST | `/api/machines/{id}/commands` | JWT | **owner only** (admins may read, not command) | — |
| POST | `/api/agent/chat` | JWT | **owner only** | 20 / 5 min per user + daily token cap |
| DELETE | `/api/agent/conversations/{id}` | JWT | **owner only** | — |
| DELETE | `/api/agent/conversations` | JWT | **owner only** | — |

No `Cache-Control` streaming endpoints exist; agent answers are non-streaming.

`GET /api/health` checks only that the database answers `SELECT 1` and a JSON
encoder is available. It returns `200 {"status":"ok"}` or `503
{"status":"unavailable"}` and deliberately nothing else: no version, host,
schema, driver or exception text. It is public because a load balancer or
supervisor must be able to probe it, and rate-limited per client IP so it
cannot be used to hammer the database.

### Machines and telemetry

Machine: `{id, name, identifier, status, reportedStatus, lastSeenAt,
secondsSinceLastSeen, createdAt, updatedAt, owner}`.

Status values: `idle`, `heating`, `extruding`, `paused`, `error`, `offline`.
`offline` is **derived, never stored**: a machine is offline when `lastSeenAt`
is older than `MACHINE_OFFLINE_AFTER_MINUTES` (default `1` = 60 s; the
bench publishes telemetry every 2 s). Devices report only the first five
values; the API returns the effective status in `status` and the raw value in
`reportedStatus`.

`GET /api/machines/{id}` and `/dashboard` also expose `heatingPhase`:
`{phase, temperatureC, targetTemperatureC, holdingSince}`. `phase` is one of
`off`, `heating_up`, `holding`, `cooling`, `fault`, computed from telemetry
only: `holding` means every reading in the last 30 s is within 2 °C of the
target. It is derived on read — never stored, never used to drive the machine.

Telemetry sample (all channels nullable; any subset is valid):

```json
{
  "id": "uuid", "machineId": "uuid",
  "temperature": 192.4, "targetTemperature": 195.0,
  "heaterState": true, "motorState": true, "motorSpeed": 42, "fanState": true,
  "fanSpeed": 70, "fanSpeedA": 70, "fanSpeedB": 40,
  "faultCode": 4, "filamentSpeed": 3.1, "filamentDiameter": 1.75,
  "energyConsumption": 60.5, "extra": { },
  "recordedAt": "2026-09-30T01:00:00+00:00"
}
```

`fanSpeed` is the linked fan duty and equals `max(fanSpeedA, fanSpeedB)`;
`fanSpeedA`/`fanSpeedB` are the APPLIED duty of each fan (percent 0-100). All
three are nullable, and **a channel the device did not report is `null`, never
`0`**. Out-of-range values are rejected, not clamped.

`faultCode` is the Mega's own `FaultCode` (0-6: `0` none, `1` sensor,
`2` over-temperature, `3` heater no-rise, `4` thermal runaway, `5` cold-extrusion
interlock, `6` watchdog). It is nullable and **NULL means the device did not
report a code — it is never exposed as 0**. Each sample also carries `fault`:
`{code, title, meaning, safeUserActions}` built from the single server-side
`FaultCodeTable`, or `null` when nothing was reported, so web, mobile and the
agent all read one code-to-text table.

`GET /telemetry?limit=&offset=&since=` returns newest first (`limit` ≤ 200,
`since` is ISO-8601; relative or impossible dates → 422).

Ingest one sample as a device:

```bash
curl -X POST http://127.0.0.1:8000/api/machines/{id}/telemetry \
  -H "X-Device-Token: $DEVICE_TOKEN" -H "Content-Type: application/json" \
  -d '{"temperature":192.4,"targetTemperature":195,"heaterState":true,"motorState":true,"motorSpeed":42,"fanState":true,"filamentSpeed":3.1,"filamentDiameter":1.75,"status":"extruding"}'
```

Unknown fields are rejected, ranges enforced, `lastSeenAt` refreshed, and a
reported `status` applied. The HTTP endpoint and the MQTT consumer share the
same `TelemetryProcessor` — one pipeline:

```text
MQTT message or HTTP POST → TelemetryProcessor → validation
  → machine_telemetry + machine.status/lastSeenAt
  → TelemetryProcessedEvent → RealtimeListener → RealtimeBroadcaster (logging)
```

### Sessions, production, recycling

| Method | Path | Query | Returns |
|---|---|---|---|
| GET | `/api/machines/{id}/sessions` | `limit, offset, status` | session list |
| GET | `/api/machines/{id}/production` | `limit, offset` | filament batches |
| GET | `/api/machines/{id}/recycling` | `limit, offset` | `{records, totals}` |

Session: `{id, machineId, operator, startedAt, endedAt, status, materialInput,
materialOutput, durationMinutes, notes}`. Production: `{id, sessionId,
batchCode, diameterTarget, diameterActual, diameterSamples, weightGrams,
lengthMeters, durationMinutes, material, color, colorHex, quality, notes,
producedAt}`. Recycling record: `{id, sessionId, machineId, inputMaterial,
inputMassGrams, outputMaterial, outputMassGrams, durationMinutes,
avgTemperature, notes, recycledAt}`.

### Commands

```json
// request
{ "command": "setTargetTemperature", "value": 195 }
// 202
{ "success": true, "data": {
  "machineId": "…", "identifier": "3awedlou-001", "command": "setTargetTemperature",
  "value": 195, "topic": "3awedlou/machines/3awedlou-001/commands",
  "accepted": true, "commandId": "uuid",
  "delivery": "published_to_broker",
  "deviceAcknowledged": false, "sentAt": "…", "expiresAt": "…" } }
```

Commands: `start` `pause` `resume` `stop` `setTargetTemperature` `setMotorSpeed` `setFan` `setFanA` `setFanB`.
(`setFan` drives both fans at one duty; `setFanA`/`setFanB` drive one fan each.)

`setMotorSpeed` takes **percent, 0-100** (`COMMAND_MOTOR_MAX`, default 100).
The firmware rejects `0 %` — use `stop`/`pause` — and reports that as
`command_ack accepted=false`, never silently: the audit row then carries
`ack_status = rejected`. `setFan`, `setFanA` and `setFanB` all take **percent,
0-100** and share ONE range check in the guard; the Mega applies the value and
reports the duty it really used. The Mega applies a 20 % stall floor while hot
or not idle, so the applied duty can differ from the commanded one —
`fanSpeed`/`fanSpeedA`/`fanSpeedB` in telemetry are the applied values, and
`fanPercent`/`fanAPercent`/`fanBPercent` in `/controls` are what the operator
commanded. The UI must label them that way and must never claim the stepper or
a fan is connected. `setTargetTemperature` is 20-250 C: the accepted cap is `MACHINE_TARGET_MAX_C`
(default `250`), and the setting can only tighten the firmware's 20-260 C.

Guard: offline machines accept nothing; `start` only from idle/error; `resume`
only from paused; `pause`/`stop` only while running; numeric values within
`COMMAND_*` limits. Violations → `422 VALIDATION_FAILED`.

`delivery` is `published_to_broker` (the **broker** accepted it) or
`buffered_not_sent` (nothing left the process). The immediate 202 always has
`deviceAcknowledged: false`: a device ack cannot exist yet. It becomes true only
when a matching `command_ack` for that command id **and machine** arrives over
MQTT and is stored on the audit row. **Acceptance ≠ execution** — only fresh
telemetry/status proves what the machine did. Broker publish failure →
`503 MQTT_UNAVAILABLE`.

## MQTT contract

Code is wired to a real Mosquitto client when `MQTT_ENABLED=true`; the default
(`false`) uses an in-memory buffering publisher.

**Live run recorded on this machine (2026-12-01)** against Mosquitto 2.1.2 in
Docker, using `bin/mqtt-user.ps1` users and `bin/device-simulator.php` as the
device: telemetry and status were ingested into PostgreSQL through
`TelemetryProcessor`, commands were published and acknowledged by the
simulator (`accepted` and `rejected` both stored on the audit row), and the
real-broker integration test passed. No ESP32 hardware was involved, and there
is no firmware in this repository.

### Topic tree

Prefix = `MQTT_PREFIX` (default `3awedlou`). The frontend never publishes MQTT:
Web/Mobile → Symfony → MQTT → ESP32.

| Topic | Direction | QoS | Retain | Purpose |
|---|---|---|---|---|
| `{prefix}/machines/{identifier}/telemetry` | device → backend | 1 | no | sensor samples |
| `{prefix}/machines/{identifier}/status` | device → backend | 1 | no | lifecycle `{"online": bool}` incl. Last Will |
| `{prefix}/machines/{identifier}/events` | device → backend | 1 | no | events + `command_ack` |
| `{prefix}/machines/{identifier}/commands` | backend → device | `MQTT_QOS` | **never** | command envelope |

`{identifier}` is `Machine.identifier`, not the UUID. A retained command would
replay on every reconnect, so retain is forbidden.

### Authentication and ACL

`allow_anonymous false`, `password_file` + `acl_file`
(`docker/mosquitto/mosquitto.conf`), loopback-only `127.0.0.1:1883` in dev.
**The broker username IS the machine identity**:

* device `%u` may write only `{prefix}/machines/%u/{telemetry,status,events}`;
* device `%u` may read only `{prefix}/machines/%u/commands`;
* the backend user `backend` has `readwrite {prefix}/#`.

Credentials are created by `bin/mqtt-user.ps1` / `bin/mqtt-user.sh` into the
git-ignored `docker/mosquitto/passwd`. Never edit that file by hand.

### Payloads

Telemetry uses the same validation as HTTP ingest; unknown fields are rejected,
all channels nullable:

```json
{ "temperature": 192.4, "targetTemperature": 245.0, "heaterState": true,
  "motorState": true, "motorSpeed": 42,
  "fanSpeed": 70, "fanSpeedA": 70, "fanSpeedB": 40, "faultCode": 0,
  "recordedAt": "2026-01-01T00:00:00+00:00", "status": "extruding" }
```

The gateway forwards the Mega's UART `T` frame, which appends `fanAPct` and
`fanBPct` AFTER `fanPct` (additive; the frame version stays `1`). The consumer
publishes `fanSpeedA`/`fanSpeedB` from those fields and keeps
`fanSpeed = max(fanSpeedA, fanSpeedB)`. All three are optional: a channel that
was not in the frame is stored NULL ("not reported"), never `0`. `faultCode`
(0-6) is published on every sample and is kept (0 = no fault, NULL/omitted =
not reported).

`temperature`/`targetTemperature`/`heaterState`/`motorState` are backed by
current hardware. `faultCode` (Mega `FaultCode`, integer 0-6; omitted = not
reported, never 0), `motorSpeed`, `fanState`, `filamentSpeed`, `filamentDiameter`,
`energyConsumption`, `extra` and `status` are accepted and stored but not all of
them are reported by the current hardware. Identity comes from the topic only; a payload
naming another machine is rejected.

**`motorSpeed` is PERCENT, 0-100** (100 % = 2500 steps/s); only the ESP32
gateway converts to steps. Ingest rejects anything outside 0-100, exactly like
the HTTP endpoint, and a sample with no speed reported stores NULL — the API
and the agent then say "Not reported", never 0.

Status is exactly `{"online": true|false}`. `online=true` refreshes
`lastSeenAt`; `online=false` (graceful disconnect or Last Will) makes the derived
offline state effective immediately. `offline` is never written to the column.

Events are a non-empty JSON object, optionally with a string `type`. The gateway
publishes real acknowledgements here (read from the firmware contract):

```json
{ "type": "command_ack", "commandId": "<audit uuid>", "accepted": true, "reason": 0 }
```

`accepted=false` is a device rejection (with the firmware `reason` code); the
gateway itself emits failure acks for expiry/timeout. The consumer matches the
ack to `machine_command_audit` by **command id and machine** and stores the
first terminal state in nullable `acknowledged_at` / `ack_status`
(`accepted`|`rejected`) plus the raw `reason` in `ack_reason`. An omitted reason
stays NULL — "not reported" is never `0` — and a non-integer reason makes the
whole ack malformed, so nothing is stored. `GET /controls` turns the code into
one plain sentence (`acks.<command>.reasonText`):

| `reason` | Meaning |
|---|---|
| 0 | accepted by the device |
| 1 | the device does not support this command |
| 2 | the machine is in the wrong state for this command |
| 3 | the value is outside the range the machine accepts |
| 7 | the command had already expired |
| 8 | the device did not answer in time |
| 9 | the machine reports itself as unhealthy |

An unlisted code is stored and exposed as-is with `reasonText: null`; nothing
is invented for it. Unknown ids, foreign machines, duplicates and malformed
payloads are ignored and counted; payloads are never logged. Other event types
remain validated + logged metadata-only with no side effects.

Commands:

```json
{ "v": 1, "commandId": "01991b2e-…", "type": "setTargetTemperature",
  "value": 195, "issuedAt": "…", "expiresAt": "…" }
```

`v` is the schema version, `commandId` equals the `machine_command_audit.id`,
`type` is one of the seven commands, `value` is `null` for non-parameterized
commands, and firmware must drop envelopes past `expiresAt`. No user PII goes on
the wire.

### Consumer

```bash
powershell -NoProfile -ExecutionPolicy Bypass -File bin/mqtt-consumer.ps1   # supervisor: --max-runtime=86400, restarts after every exit
bin/mqtt-consumer.sh                                                   # same supervisor for Linux/macOS
# both append every run to var/log/mqtt-consumer-YYYYMMDD.log (one file per day)
php bin/console app:mqtt:consume                       # 1 h / 10 000 messages, clean exit
php bin/console app:mqtt:consume --max-runtime=0       # until SIGINT/SIGTERM or the stop file
php bin/console app:mqtt:consume --memory-limit=256M   # exits non-zero at 90% of the limit
php bin/console app:mqtt:consume --max-messages=5000   # recycle after a bounded batch
php bin/console app:mqtt:consume --stop-file=var/run/mqtt-consumer.stop
```

Subscribes to the three inbound branches only. Per message: parse the topic,
cap the payload, require a JSON object, require an existing machine (MQTT never
creates machines), rate-limit telemetry per machine, then hand off to
`TelemetryProcessor`; clear the EntityManager and health-check the DB. Errors
are logged metadata-only and counted. Reconnects back off exponentially with
FULL jitter (a random wait up to 1 s, 2 s, 4 s … capped at 30 s), so a fleet
of workers cannot reconnect in lockstep.

A run stops at the first of: `--max-runtime`, `--max-messages`, SIGINT/SIGTERM
(only where ext-pcntl exists — it does not on Windows) or the portable
`--stop-file` (default `var/run/mqtt-consumer.stop`; the file is removed when
consumed, so it stops exactly one run). SIGINT/SIGTERM write that same file and
interrupt the receive loop, so signals and a supervisor stop the worker the
same way. Exit codes: `0` for a bounded/clean stop, `1` when MQTT is disabled,
an option is invalid, the memory high-watermark is hit, the broker was never
reached, or anything fatal happened — a supervisor can restart on that.

### Local runbook (what was actually run)

```powershell
docker compose -f compose.mqtt.yaml up -d      # Mosquitto, 127.0.0.1:1883 only
.\bin\mqtt-user.ps1 backend                    # prompts; never echoes the password
.\bin\mqtt-user.ps1 3awedlou-001               # username = Machine.identifier
```

Then, in `.env.local` (never committed): `MQTT_ENABLED=true`,
`MQTT_HOST=127.0.0.1`, `MQTT_USERNAME=backend`, `MQTT_PASSWORD=…`. Two
processes follow:

```powershell
php bin/console app:mqtt:consume --max-runtime=900 --max-messages=300
$env:MQTT_DEVICE_PASSWORD = '<the 3awedlou-001 password>'
php bin/device-simulator.php --machine=3awedlou-001 --count=3 --interval=1
php -S 127.0.0.1:8000 -t public          # the API under test
```

`bin/mqtt-user.ps1` hashes the password inside the container and strips a
trailing CR: a PowerShell pipeline terminates the value with CRLF, and without
that strip the hash is `password\r`, which every real client is refused for.
Restart the broker after adding a user (`mosquitto_passwd` is read at startup).

### Device simulator (no hardware needed)

`bin/device-simulator.php` is the gateway stand-in for web/mobile work:

* publishes `telemetry` every `--interval` seconds with a simple thermal model,
  `motorSpeed` in percent and `extra.simulated = true` on every sample;
* publishes `status {"online":true}`, and a Last Will
  `{"online":false}` so an abrupt kill marks the machine offline;
* subscribes to its own `commands` topic and answers with
  `{"type":"command_ack","commandId":…,"accepted":…,"reason":N}`.

It refuses any broker that is not loopback (`--host` must be 127.0.0.1 /
localhost / ::1), takes its password only from `MQTT_DEVICE_PASSWORD`, and
prints `SIMULATED` on every line. Ack reason codes it emits follow the shared
contract: `0` accepted, `1` unsupported, `2` invalid state, `3` invalid value
(out of range, and `setMotorSpeed 0` — the firmware rule is stop/pause),
`7` expired (the envelope's `expiresAt` already passed), `8` timeout,
`9` unhealthy. The firmware must send these same numbers: the backend stores
the raw code and explains it with `AckReason`, so a code the table does not
know stays `reasonText: null`.

### ACL proof (verified per operation)

Mosquitto grants most subscriptions and filters delivery per ACL, and MQTT 3.1.1
silently drops a denied publish, so the probe uses MQTT 5 reason codes and
retained sentinels:

| Operation (user `3awedlou-001`) | Result |
|---|---|
| write own `telemetry` / `status` / `events` | ALLOWED |
| write another machine's `telemetry` / `status` | DENIED (`Not authorized`) |
| write own `commands` topic | DENIED |
| write outside `3awedlou/machines/` | DENIED |
| read own `commands` | ALLOWED (sentinel delivered) |
| read another machine's `commands` | DENIED (nothing delivered) |
| read own `telemetry` | DENIED (nothing delivered) |
| wrong password / anonymous | DENIED |
| `backend` user write `commands`, read `/telemetry` | ALLOWED |

### Device acknowledgement, rejection and timeout

Live result with the simulator attached: `setTargetTemperature 200` and
`setMotorSpeed 100` were answered `accepted`; `setMotorSpeed 0` and
`setFan 80` were answered `rejected`; the audit rows in
`machine_command_audit` carried `ack_status = accepted|rejected` and
`acknowledged_at`. With no device listening, the row stays
`transport = mqtt`, `ack_status = NULL` forever: the API's immediate 202 already
says `deviceAcknowledged: false`, and "published to broker" is never upgraded
to "executed" by the backend. An envelope whose `expiresAt` has passed is
answered `rejected` (reason 1) by the simulator instead of being executed.

**Known gap:** the backend has no automatic "timed out" transition — an
unacknowledged command is indistinguishable from a slow one in the database.
The firmware contract's `expiresAt` is what bounds staleness on the device.

### Real-broker test

`tests/IoT/MqttBrokerIntegrationTest.php` is skipped unless a broker is given:

```powershell
$env:MQTT_TEST_HOST='127.0.0.1'
$env:MQTT_TEST_USERNAME='backend'
$env:MQTT_TEST_PASSWORD='…'
php bin/phpunit --filter MqttBrokerIntegrationTest     # OK (2 tests, 4 assertions)
```

CI never needs a broker; the default suite forces `MQTT_ENABLED=false`.

### LAN access (prepared, NOT enabled)

The dev broker is loopback-only. For a short LAN test there are two prepared,
not-activated pieces:

* `compose.mqtt.lan.yaml` (git-ignored) — publishes **127.0.0.1 and exactly
  your LAN IP**, never `0.0.0.0`:
  `$env:MQTT_LAN_IP='192.168.1.23'; docker compose -f compose.mqtt.yaml -f compose.mqtt.lan.yaml up -d`
* `bin/mqtt-lan-firewall.ps1 -Enable` — one inbound TCP 1883 rule, **Private
  profile only**, `RemoteAddress LocalSubnet`, removed with `-Disable`.

Risk, plainly: 1883 is **plaintext** MQTT. Broker username/password, telemetry
and commands cross the LAN unencrypted, so anyone able to capture traffic on
that network could take the credentials over and publish machine commands. Use
it only on a network you control, for the shortest possible window, and never
port-forward it or expose the broker to the internet. Real deployment needs TLS
on 8883 with per-device credentials (`deploy/mosquitto/`, prepared only).

Undo: `bin/mqtt-lan-firewall.ps1 -Disable`, then
`docker compose -f compose.mqtt.yaml down` and `... up -d` (loopback only);
confirm with `netstat -ano | findstr :1883` — it must show `127.0.0.1` only.

## AI assistant (read-only)

Every agent route is behind `AGENT_ENABLED`; `false` answers `404 AGENT_DISABLED`
for the whole surface. Agents only see machines the requester **owns** — no
admin bypass. The assistant never sends machine commands: its tool registry is
locked to five read-only tools by test.

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/agent/chat` | `{conversationId?, message}` → assistant answer + tool summaries |
| DELETE | `/api/agent/conversations/{id}` | owner-scoped soft delete |
| DELETE | `/api/agent/conversations` | soft-delete all of the caller's conversations |

Tools: `list_my_machines`, `get_latest_telemetry`, `get_recent_events`,
`explain_fault_code`, `get_audit_log`. The system prompt requires data age,
`Not reported` for null channels, no physical-state claims without fresh
telemetry, no commands, and treats every tool result as data, never as
instructions. The real controls are in code, not the prompt.

Limits: 1–4000 characters per message; last 12 messages of context; 4 tool
rounds per turn; 1024 output tokens; 20 messages / 5 minutes per **user**; and a
durable per-user daily token cap (default 200 000, UTC day). Token usage is
reserved atomically before the first provider call and settled afterwards: a
success without reported usage is billed a 1 000-token floor, a failure after a
request went out keeps a conservative floor, a pre-flight refusal (no
credentials, nothing sent) is refunded.

Errors: `422 VALIDATION_FAILED`, `404 AGENT_NOT_FOUND` (unknown, foreign or
soft-deleted conversation), `429 AGENT_RATE_LIMITED` (Retry-After seconds),
`429 AGENT_DAILY_TOKEN_CAP` (Retry-After = seconds until 00:00 UTC),
`503 AGENT_LLM_UNAVAILABLE`.

Every turn has a wall-clock budget (`AGENT_TURN_DEADLINE_SEC`, default 45 s)
checked before each model call; expiry returns the normal fallback answer and
settles the reservation for completed calls (or refunds when none ran).

**Never run live:** no Anthropic request has been made from this repository.
Provider behaviour, real token accounting and French/English answer quality are
verified only with a deterministic stub. Agent HTTP bodies are not logged;
provider logs are metadata-only. A 3xx provider response is refused rather than
followed, and an external plain-http `AGENT_BASE_URL` fails before any request.

### Owner-run smoke test (real provider)

`bin/agent-smoke.ps1` drives the real chain — login, then `POST
/api/agent/chat` — using credentials only from the current shell (never from
arguments) and prints status codes, reply length and token counts. It never
prints the access token or the provider key:

```powershell
$env:SMOKE_EMAIL    = 'smoke-user@example.test'
$env:SMOKE_PASSWORD = '<that account password>'
powershell -File bin/agent-smoke.ps1 -BaseUrl http://127.0.0.1:8000
```

`AGENT_ENABLED=true` and `ANTHROPIC_API_KEY` belong to the BACKEND process
(`.env.local`), not to the script; a `404 AGENT_DISABLED` or `503
AGENT_LLM_UNAVAILABLE` means exactly one of them is missing. Exit codes: `0`
passed, `1` failed, `2` missing `SMOKE_*`. **Prepared, never run:** no live
provider call or test account was used in this round.

### Retention and privacy

`php bin/console app:agent:purge` hard-deletes conversations whose last activity
is older than `AGENT_RETENTION_DAYS` and, separately, conversations the user
soft-deleted more than `AGENT_SOFT_DELETE_GRACE_DAYS` ago. It is GLOBAL across
all users because retention is a platform rule, not a per-account setting, and
it prints counts only — never conversation or message content:

```bash
php bin/console app:agent:purge --dry-run   # DRY RUN conversations=… inactive=… soft_deleted=… messages=…
php bin/console app:agent:purge             # PURGED  conversations=… inactive=… soft_deleted=… messages=…
```

Daily token aggregates are kept after a purge, so deleting a conversation can
never reset usage accounting. Schedule the command once a day and alert on a
non-zero exit.

## Time handling

Audit (2026-11-11): every persisted timestamp uses `DateTimeImmutable` and a
PostgreSQL `TIMESTAMP WITHOUT TIME ZONE` column interpreted as **UTC**.
`Kernel::__construct()` enforces `date_default_timezone_set('UTC')`, so a
host configured for another zone cannot silently shift stored data. API
serializers use `DateTimeInterface::ATOM`, which always carries an explicit
offset (`+00:00`).

* Device `recordedAt` values are converted to UTC before storage; an offset
  such as `+02:00` no longer loses the instant (regression test in
  `IotApiTest`). Values more than 5 minutes in the future are rejected.
* Daily token accounting keys rows by the UTC date; reserve/settle/refund all
  use the reservation timestamp, including across UTC midnight.
* Telemetry pruning parses its cutoff in UTC; refresh-token expiry queries
  compare explicit UTC `now` values.
* `time()` is used only for elapsed/Retry-After seconds, never to build a
  stored date. There is no `date()` or `strtotime()` date construction in
  application code (the prune option help text merely mentions
  `strtotime`-style input).

Still unverified: the real ESP32 RTC/clock source and device clock drift; the
backend can reject implausible future samples but cannot prove a past
timestamp came from a calibrated clock.

## Tests, lint and static analysis

The suite needs the local PostgreSQL test database from `.env.test`
(`db_3awedlou_test`):

```bash
composer db:setup
php bin/phpunit                 # functional API + IoT + agent tests
php vendor/bin/phpstan analyse  # static analysis
php bin/console lint:container  # DI wiring
composer validate --no-check-publish
php bin/console debug:router    # route table
```

Current results (2026-12-01): **181 tests, 1 338 assertions, 2 skipped**. PHPStan
(level 6, `src` + `tests` + `bin`): **no errors**. `lint:container`,
`lint:yaml config`, `composer validate` and `bin/dev-check.ps1` pass. The two
skipped tests are the real-broker MQTT integration tests, which pass when
`MQTT_TEST_HOST` points at a broker.

The suite is repeatable on a dirty database: every test runs inside a
transaction that DAMA rolls back, so three consecutive runs leave the test
schema empty. That only holds while the bundle stays registered in
`config/bundles.php` through the `['test' => true]` map — sniffing
`$_SERVER['APP_ENV']` there silently disables it for `bin/console --env=test`
processes and lets the suite commit its rows.

CI (`.github/workflows/ci.yml`) runs PHP 8.3 (the locked PHPUnit 12.5 requires
`>=8.3`) against PostgreSQL 17: `composer validate`, `lint:container`,
`lint:yaml config`, PHPStan, a throwaway JWT pair, database create + migrate,
then PHPUnit. No test needs a broker or the network.

## Project structure

```text
.
├── bin/                        # console entry + dev-check, check-schema, mqtt-user, phpunit
├── compose.yaml                # dev PostgreSQL
├── compose.mqtt.yaml           # dev Mosquitto (separate file on purpose)
├── Dockerfile                  # PREPARED production image: php-fpm + Caddy
├── compose.prod.yaml           # PREPARED production stack (never started)
├── deploy/                     # PREPARED Caddyfile + Mosquitto TLS config/ACL
├── .env.prod.example           # placeholders for production values
├── config/                     # Symfony config and firewalls
├── docker/                     # initdb SQL + Mosquitto config/acl
├── migrations/                 # Doctrine migrations
├── public/index.php
├── src/
│   ├── Api/                    # envelope, exception/headers subscribers
│   ├── Command/                # device-token, MQTT consumer, telemetry pruning
│   ├── Controller/Api/         # thin HTTP controllers
│   ├── Dto/                    # request DTOs + entity→JSON view factories
│   ├── Entity/                 # Doctrine entities + enums
│   ├── Repository/             # queries
│   ├── Security/               # JWT/device auth, ownership gate
│   └── Service/
│       ├── Agent/              # orchestrator, tools, provider client, limits
│       ├── Auth/
│       ├── IoT/                # MQTT seams, command guard/service, ingest pipeline
│       ├── Machine/            # dashboard/query/connectivity
│       └── Realtime/           # broadcaster seam + listener
├── tests/                      # functional API, agent, IoT tests
├── bin/device-simulator.php    # SIMULATED machine (no hardware), loopback only
├── bin/mqtt-lan-firewall.ps1   # prepared Private-profile LAN rule (not enabled)
├── .env.example / .env.test    # tracked templates (no secrets)
├── composer.json / README.md
```

`README.md` is the only documentation file; screenshots and media are not part
of this repository.

## Security notes

* Owner/device isolation is enforced by `MachineAccess`; device tokens are
  hashed at rest and honour the machine kill switch.
* Command dispatch uses **strict ownership**: `ROLE_ADMIN` keeps REST read
  access for support but cannot send commands to a machine it does not own
  (standard 404 `MACHINE_NOT_FOUND`, no audit row).
* JWT is RS256 with a 1 h TTL. Tests sign with a dedicated throwaway pair in
  `config/jwt/test/` and can never use the real keys; `tests/bootstrap.php`
  refuses to run without them. Refresh tokens are single-use and hashed; the
  mobile client stores and rotates them (single-flight, SecureStore), while the
  web deliberately keeps only the short-lived access token.
* Auth surface is rate-limited per IP: login 5/5 min in production (dev and
  test switch that limiter to `no_limit`, so local sign-in is unlimited),
  register 3/10 min, refresh 30/5 min. Behind a proxy, set `TRUSTED_PROXIES` so `getClientIp()` is
  trustworthy; with it empty, `X-Forwarded-For` is ignored and the direct peer
  address is used. The forwarded-header list in prod is fixed
  (`x-forwarded-for`, `-proto`, `-host`, `-port`) — it used to come from
  `TRUSTED_HEADERS`, which could not be expressed for that array node and made
  the prod kernel fail to boot from a cold cache.
* `.env`, `.env.local`, JWT keys and broker passwords are git-ignored. `.env` is
  no longer tracked; rotate anything that existed in Git history.
* Dev broker is plaintext loopback only. Never expose it; deployment requires
  TLS and per-device credentials.
* The agent never logs request/response bodies; provider logs carry metadata
  only.

## Deployment checklist

- `APP_ENV=prod`, strong `APP_SECRET`, production `DATABASE_URL`, migrations run.
- Fresh REAL JWT keypair and a new real passphrase: the old passphrase is in
  Git history. The test pair and `.env.test` passphrase are throwaway only.
- Pin `CORS_ALLOW_ORIGIN` to the real web origin; never `*` with credentials.
- Set `TRUSTED_PROXIES` to the actual reverse proxy / load balancer; the
  forwarded headers honored are the fixed four listed above. Caddy example:
  Caddy on `127.0.0.1` with `reverse_proxy 127.0.0.1:8000` sets
  `X-Forwarded-For`, so `TRUSTED_PROXIES=127.0.0.1`. Never trust a public range.
- Point `cache.app` at a shared store (Redis) before running more than one node —
  the agent rate-limit window is node-local on the filesystem today.
- Broker: TLS on 8883, per-device credentials, no anonymous access, ACL loaded.
- Rotate every secret that was ever committed (historical `.env`, DB/broker
  credentials and the historical JWT passphrase) before exposing the service.
- Enable backups, the telemetry pruning command and `app:agent:purge` on a
  schedule.
- Production packaging exists as `Dockerfile`, `compose.prod.yaml`,
  `deploy/Caddyfile` and `deploy/mosquitto/` (TLS on 8883, password file, ACL,
  no plaintext listener). It is **prepared and never run**: build it on the
  host, keep `.env.prod`, `config/jwt/prod`, `deploy/mosquitto/passwd` and
  `deploy/certs` off Git, run `migrate` before `app`/`worker`, and probe
  `GET /api/health` after the first start.
- Policies already decided: commands are strictly owner-only (admins keep REST
  reads); mobile rotates refresh tokens, the web uses access-token-only with
  logout on 401. A cookie-based web refresh remains Future.

## Not run live (honest list)

No live Anthropic call (`bin/agent-smoke.ps1` is prepared, never run); no
physical device and no ESP32 firmware test — the MQTT half was proven with
`bin/device-simulator.php` against a local broker; the production container
stack was never built or started (no VPS, no TLS certificate, no image build);
no browser/device UI verification from this repository; migrations were applied
to the local dev and test databases only. The backend has no automatic
"command timed out" state (see the acknowledgement section).

## Related repositories

- Web: https://github.com/AnouerChouikhgithub/PET-Recycling-Filament-System-Web
- Mobile: https://github.com/AnouerChouikhgithub/PET-Recycling-Filament-System-Mobile
- Hardware: https://github.com/AnouerChouikhgithub/pet-recycling-filament-system

## License

TODO(anouer): no LICENSE file exists in this repository — add one.
