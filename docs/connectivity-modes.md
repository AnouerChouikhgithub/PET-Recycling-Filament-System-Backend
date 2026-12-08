# Reaching the apps "directly": three connectivity modes

Status: design proposal. No production topology has been started from this
document. Nothing here has been verified on a public server.

## 1. The question

Today the chain is:

    Mega  <->  ESP32 gateway  --Wi-Fi/MQTT-->  Mosquitto on my PC (LAN)
                                              |
                                              +--> Symfony backend on my PC
                                                     |
                                                     +--> web app
                                                     +--> phone app

The PC is in the middle of everything. If it is off, the apps show nothing and
no command can reach the machine. The goal is that the machine reaches the apps
"directly", which can mean three different things. They are compared below.

## 2. What the code already has (facts, not plans)

| Piece | Today | Where |
| --- | --- | --- |
| Device -> broker credentials | one broker user per machine (username == `Machine.identifier`), password file git-ignored | `docker/mosquitto/`, `bin/mqtt-user.*` |
| Topic isolation | ACL `pattern .../machines/%u/...`: a device can only write its own three branches and read its own commands | `docker/mosquitto/acl` |
| Command safety | `MachineCommandGuard` (state + range), audit row before publish, HTTP 503 on broker failure | `src/Service/IoT/MachineCommandService.php` |
| Device acknowledgement | gateway publishes `command_ack`, backend matches it to the audit row | `MqttMessageHandler::handleCommandAck()` |
| Reconnect, backend | non-blocking retry with backoff (bounded) | `MqttReconnectBackoff`, `PhpMqttConnection` |
| Reconnect, ESP32 | Wi-Fi retry 4 s, MQTT retry 3 s doubling to 30 s, re-subscribe on every CONNACK | `firmware/esp32-gateway/esp32-gateway.ino` |
| Reconnect, apps | polling every 10 s (WebSocket not deployed yet) | `realtimeService` in web and mobile |
| Broker TLS | prepared: `deploy/mosquitto/mosquitto.conf` listens on **8883 only**, TLS 1.2, password + ACL, no plaintext listener | `deploy/mosquitto/` |
| HTTPS for the API | prepared: Caddy with automatic certificates, HSTS, body cap | `deploy/Caddyfile` |
| One-VPS topology | prepared, **never run**: postgres + mosquitto + app + worker + migrate | `compose.prod.yaml` |
| Backend client TLS | supported: `MQTT_TLS=true` sets `setUseTls(true)` | `src/Service/IoT/PhpMqttConnection.php` |
| Gateway TLS | **missing**: `#if MQTT_TLS` stops the build with "needs a CA cert loader" | `firmware/esp32-gateway/esp32-gateway.ino` |

So option A is 70 % prepared in the repository and 0 % executed. The one real
code gap for A is TLS on the ESP32.

## 3. Option A - backend and broker on a VPS (the PC is not needed)

The ESP32 talks to a broker on a rented server over TLS. The backend and the
database run on the same server. Web and phone talk HTTPS to the API. The phone
can be on any network.

### What to buy or set up

* One small VPS: 2 vCPU, 2 GB RAM, 20 GB SSD, Docker allowed. Typical price
  4-10 EUR/month. Postgres fits on the same VPS for one machine; a managed
  Postgres (5-15 EUR/month) is optional, not required.
* One domain name (10-15 EUR/year) with two names: `api.<domain>` and
  `mqtt.<domain>`.
* Nothing else. No static IP at home, no port forward, no router change.

### Security

* HTTPS: Caddy gets a Let's Encrypt certificate automatically for `api.<domain>`
  (`deploy/Caddyfile`). HSTS is already set.
* MQTT: 8883 with TLS 1.2, per-device username/password, and the ACL pins each
  device to its own topic branch. There is no plaintext listener at all.
  The broker port is the only extra port opened; it never reaches Postgres.
* Command guard and audit are NOT bypassed: the guard, the audit row and the
  `command_ack` matching stay exactly where they are, inside the backend. The
  device still cannot start heating by itself: the firmware only acts on a
  signed-enough envelope (Bounded TTL + CRC on the UART) that the backend
  produced after the guard passed.
* The ESP32 opens an outbound connection only. No inbound port on the machine,
  no NAT traversal, nothing to expose on the home network.
* Secrets: `secrets.h` on the device (git-ignored), `.env.prod` on the server
  (git-ignored), certificates in `deploy/certs` (git-ignored).

### Reconnect

* ESP32: already implemented (Wi-Fi 4 s, MQTT 3 s -> 30 s backoff, re-subscribe
  on CONNACK). A server reboot costs at most 30 s of telemetry.
* Backend worker: `app:mqtt:consume` reconnects with backoff (already
  implemented). Run it under systemd or compose `restart: unless-stopped`.
* Apps: polling today; a phone that loses the network recovers on the next poll.
* If the internet link at the machine drops, telemetry stops and the backend
  marks the machine offline after `MACHINE_OFFLINE_AFTER_MINUTES`. Commands are
  refused while offline (guard rule 1). Nothing is queued and silently replayed.

### Effort

* Server work: medium, mostly operations (about half a day the first time).
* Firmware work: **small but real** - load a CA certificate, set port 8883,
  enable `MQTT_TLS` (today the build refuses it).
* Backend work: none required (TLS flag + env), one migration run.
* App work: none in code; one environment value per app.

## 4. Option B - LAN only (phone and web reach the backend on the same network)

The PC stays, or a small always-on computer replaces it. Everything is on one
network. The internet is not involved.

### What to buy or set up

* Nothing, if the PC stays on whenever the machine runs.
* Or a Raspberry Pi 4/5 class computer (60-120 EUR) with the same compose stack,
  so the PC is free.
* A DHCP reservation (fixed LAN address) for that computer, and for the ESP32 if
  you want a stable address.
* One firewall rule for the LAN interface (port 8000/443 and 1883).

### Security

* WPA2/WPA3 on the Wi-Fi, broker on 1883 with per-device credentials + ACL.
* No TLS by default: anyone on the LAN who can sniff can read the traffic. TLS
  inside the LAN is possible but the phone must trust a private CA, which is
  manual work on Android and iOS.
* Android blocks cleartext HTTP by default and iOS blocks it through ATS, so a
  plain `http://192.168.x.x:8000` API needs a network-security exception in the
  app build. That is a real change to the mobile project, not just a setting.
* Guard and audit stay in the backend - good - but the backend is only reachable
  from that network, so a stolen phone on the same Wi-Fi is a bigger risk than
  in option A.

### Reconnect

* Same code paths as today. Nothing new to build.
* Phone leaves the LAN (mobile data, another building) = no control and no data.
  This is the reason B cannot be the only mode.

### Effort

* Lowest code effort (zero), medium operations effort, and a permanent
  limitation: no remote access.

## 5. Option C - the ESP32 serves its own HTTP/WebSocket API

The apps talk to the device. The device is the server.

### What to buy or set up

* Nothing extra, if the phone is on the same LAN as the machine.
* For access from outside, a port forward or a tunnel to one ESP32: this puts a
  device that drives a 245 C heater directly on the internet.

### Security

* The device must implement: user accounts or bearer tokens, TLS with a
  certificate (self-signed means pinning every certificate in every app build),
  rate limiting, and its own request parsing. Every one of these is new
  firmware code on a 240 MHz chip with a few hundred kilobytes of free RAM.
* **The guard and the audit move to the device, or are bypassed.** Today the
  audit trail (`machine_command_audit`: who sent what, when, and whether the
  device acknowledged it) lives in the backend. On the device there is nowhere
  to keep it, so "who pressed Start" would be lost. That breaks the rule in the
  specification that the guard and audit must not be bypassed.
* The backend would still be needed for history, sessions, production records
  and the AI assistant, so C does not remove the backend - it adds a second,
  weaker control path.
* Attack surface: a device that accepts commands over HTTP from the LAN is
  reachable by any device on that LAN, including a compromised phone. Because
  the safety layer is in the Mega, the heater cannot be forced on - but the
  motor, the fans and the setpoint can be set by anyone who reaches it.
* OTA update becomes mandatory, and there is no OTA path today.

### Reconnect

* A phone reconnect is trivial (HTTP). But a WebSocket on an ESP32 dies on every
  Wi-Fi hiccup, and there is no offline window: when the phone is away, nothing
  is recorded.

### Effort

* Highest firmware effort (HTTP server, auth, TLS, WebSocket, JSON parsing,
  memory limits), plus app work (a second transport), plus every security
  control implemented twice.
* I recommend against C as the only path. It could be a future "local console"
  next to A, never instead of A.

## 6. Recommendation

**Option A: one VPS with Caddy (HTTPS) + Mosquitto 8883 (TLS) + Postgres, with
option B kept as the bench/dev mode.**

Reasons, in order:

1. It is the only option that works when the phone is not on the machine's
   network, which is the actual complaint.
2. The security controls that already exist (guard, audit, per-device
   credentials, ACL) stay exactly where they are, and TLS is added on both
   hops. Nothing is bypassed.
3. Most of the topology already exists in the repository as prepared, unrun
   files, so the remaining work is one firmware feature (CA certificate) plus
   operations.
4. The PC can be switched off. Development stays on the LAN with option B, so
   the bench workflow does not change.

### Exact steps

1. Buy the VPS and the domain. Create two DNS A records: `api.<domain>` and
   `mqtt.<domain>` -> VPS address.
2. On the VPS: install Docker and the compose plugin. Clone this repository.
3. `cp .env.prod.example .env.prod` and fill every CHANGE_ME value. Set
   `APP_DOMAIN=api.<domain>`, `ACME_EMAIL=<your mailbox>`, `MQTT_HOST=mqtt.<domain>`,
   `MQTT_PORT=8883`, `MQTT_TLS=true`, `CORS_ALLOW_ORIGIN=^https://app\.<domain>$`.
4. JWT keys: `php bin/console lexik:jwt:generate-keypair --env=prod` into
   `config/jwt/prod` (git-ignored, mounted read-only).
5. Certificates for the broker: `deploy/certs/ca.crt`, `server.crt`,
   `server.key` (git-ignored). With a public CA you can use the same Let's
   Encrypt certificate for `mqtt.<domain>`.
6. Device credentials: `mosquitto_passwd deploy/mosquitto/passwd 3awedlou-001`
   (the username MUST equal `Machine.identifier`) and copy the same password
   into the device's `secrets.h`.
7. `docker compose -f compose.prod.yaml build`, then `up -d`. The `migrate`
   service runs the Doctrine migrations once; `app` and `worker` wait for it.
8. Publish the web build and point it at `https://api.<domain>`:
   `VITE_API_BASE_URL=https://api.<domain>/api` (build-time value).
9. Mobile: set the same API base in the mobile environment file and rebuild the
   app. No code change; the HTTPS certificate is a public one, so no pinning.
10. Firmware (needs your flash, I will not flash): add the CA certificate to
    `firmware/esp32-gateway/secrets.h` and implement the TLS path (see below),
    then set the broker host to `mqtt.<domain>` and the port to 8883.

### Changes per repository

**Firmware (`firmware/esp32-gateway/`)**

* `esp32-gateway.ino`: remove the `#error` on `MQTT_TLS`; when
  `MQTT_TLS == 1` call
  `mqttClient.setSecure(true)` and `mqttClient.setCaCert(caCertPem,
  strlen(caCertPem))` before `connect()`, and use port 8883.
* `config.h`: `MQTT_PORT_DEFAULT 8883`, `MQTT_TLS 1`.
* `secrets.example.h`: add `MQTT_CA_CERT` (a `const char[]` PEM) and keep
  `MQTT_BROKER_HOST` / `MQTT_PORT` overridable by build flag.
* No change to the command path, the fan floor, or the safety layer.

**Backend**

* No code change. Set `MQTT_TLS=true`, `MQTT_HOST`, `MQTT_PORT` in `.env.prod`.
* Run the migrations (already in `compose.prod.yaml`).
* Keep one worker (`app:mqtt:consume`) with `restart: unless-stopped`.

**Web**

* One build-time environment value (`VITE_API_BASE_URL`). No code change.

**Mobile**

* One environment value (API base). No code change.

### What still has to be checked on the real system

* The ESP32 TLS path has never been compiled or run. It needs your flash and a
  bench test against the real broker.
* `compose.prod.yaml`, `deploy/Caddyfile` and `deploy/mosquitto/*` are marked
  "PREPARED, NEVER RUN". The first `up -d` is the first test.
* I could not test any of this: no VPS, no domain, and no broker with TLS was
  available.

## 7. Questions I need answered to finish this

1. Domain name: do you own one, and may I use `api.` and `mqtt.` subdomains?
2. Budget ceiling per month for the VPS, and do you want the database on the
   same VPS or managed?
3. Must the phone work outside your home network? (If no, B is enough and much
   cheaper.)
4. Is one machine the target for the next months, or several? (Several needs
   the per-device credential routine to be scripted, and a fleet view.)
5. Who flashes the ESP32, and when can a TLS build be tested on the bench?
6. Do you accept a public CA certificate on the device, or must the broker use
   your own CA (which then has to be shipped to every device)?
