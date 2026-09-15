# Granding FacePro2 → DTR Integration via Direct ADMS Push

**Date:** 2026-09-15
**Status:** Approved (design phase) — pending implementation plan

## Problem

A new Granding FacePro2 face/fingerprint/card terminal is being added as a
second biometric entry point (in addition to the existing guardhouse GT200).
Unlike the GT200, the FacePro2 has its own internet connectivity, so it does
not need an on-site relay PC — it can push attendance data straight to the
backend the same way the GT200's `Cloud Server`/ADMS setting works, just
pointed at the public server instead of a LAN-bound Atlas Sentinel agent.

## Goal

FacePro2 punches land in DTR automatically, within seconds, by pushing
directly over the internet to the Laravel backend using the device's native
ADMS protocol — no relay agent, no manual file handling.

## Relationship to the existing GT200 integration

The GT200 integration (`docs/superpowers/specs/2026-07-23-granding-atlas-biometric-integration-design.md`)
already built the reusable half of this: `biometric_logs`, `AttlogLineParser`,
`BiometricImportService`, `DTRService::generate()` triggering, and the
`BiometricPunchRecorded` broadcast. This design reuses all of that. It does
**not** touch or require Atlas Sentinel — Plan 2 (the paused
`BiometricBridgeWorker` in `~/bugsaymis-ict-agent`) stays parked and
irrelevant to FacePro2; it remains only a future option if the GT200 itself
is ever moved to live push.

## Protocol (confirmed shape, one open item)

Granding's own product docs describe FacePro-series devices working with
cloud/ADMS server software (UTime Master / BioTime) the same way ZKTeco's
ADMS/iClock protocol works — Granding devices are part of that same
device/protocol family, consistent with how the GT200's own manual `.dat`
export already matches the format below.

Confirmed against public ADMS/iClock reference implementations:

- Fixed, **firmware-defined** paths — not configurable beyond host/port on
  the device itself:
  - `GET /iclock/cdata?SN=<serial>&options=all&pushver=<ver>` — handshake.
  - `POST /iclock/cdata?SN=<serial>&table=ATTLOG` — punch push. Body is
    tab-separated, one record per line, CRLF-separated:
    `PIN\tDateTime\tStatus\tVerify\tWorkCode\t...` — this is the exact
    format `AttlogLineParser` already parses (column 1 = badge/PIN, column
    2 = datetime, column 3/4 = check-type code).
  - `GET /iclock/getrequest?SN=<serial>` — device polls for pending admin
    commands.
  - `POST /iclock/devicecmd?SN=<serial>` — device reports command results.
- Server must respond in **plain text**, not JSON — successful pushes get
  literal `OK`; handshake gets a small block of `Key=Value` config lines.
- Device identifies itself by hardware serial number (`SN`) in the query
  string. There is no bearer-token/header auth in the protocol — trust is
  established by SN allowlisting, optionally reinforced by a
  device-specific communication key if the firmware exposes one.

**Open item — must verify before implementation is considered done:** the
exact set of `Key=Value` fields the FacePro2 firmware expects back from the
handshake (poll interval, transfer flags, whether it requires
`Realtime=1`, etc.) is not in any publicly available Granding documentation
— ADMS is explicitly not an officially published protocol. The plan ships a
conservative minimal handshake responder and treats matching it against the
device's actual behavior as a required verification step once the physical
unit is reachable, exactly like the GT200 spec left its own wire contract as
an on-site validation item.

**Second open item — must verify before go-live:** whether the FacePro2's
Cloud Server/ADMS setting supports HTTPS at all. Production
(`crcmis-alb`) is HTTPS-only, TLS 1.3, and Cloudflare sits in front of it
with HSTS enabled. Many low-cost biometric terminals only support plain
HTTP push, on the assumption the target network is trusted — which is
exactly why the GT200 design routed through a LAN-local relay instead of
the internet. If the FacePro2 turns out not to support HTTPS, this
design's core premise (device talks straight to the internet) does not
work as-is and would need re-scoping (e.g., falling back to the same
relay-agent pattern GT200 uses). This must be checked in the device's
Comm/Network menu during Phase 0, before backend work is considered
validated.

## Architecture

```
FacePro2 (internet-connected, Cloud Server/ADMS target = mis.crc.pshs.edu.ph)
   → HTTPS POST /iclock/cdata?SN=...&table=ATTLOG  (raw attlog-format body)
   → Cloudflare (needs a WAF allowlist for this path — see Risks)
   → AdmsPushController (new, stateless, no CSRF, no Sanctum)
   → validates SN against biometric_devices (connection_mode='adms_direct', is_active)
   → shared BiometricPunchProcessor (extracted, see below)
       → BiometricImportService ingest (existing AttlogLineParser)
       → DTRService::generate() per distinct (user_id, date), deduped
       → BiometricPunchRecorded broadcast
   → responds literal "OK"
```

### Extracting shared punch-processing logic

`BiometricPunchIngestController::store()` (the existing GT200/bridge
endpoint) already contains the full "ingest → resolve names → broadcast →
dedup DTR generate" sequence. Rather than duplicating that in the new
`AdmsPushController`, extract it into a small service (e.g.
`BiometricPunchProcessor::process(string $rawBody, string $deviceKeyOrSerial): array`)
that both controllers call. This keeps the two controllers thin and
transport-specific (auth style + response format only) while the actual
punch-handling logic has one implementation, per the project's existing
pattern of sharing format/logic knowledge between ingestion paths
(`AttlogLineParser` already does this for parsing).

## Data model changes (additive/nullable only)

`biometric_devices` currently assumes every row is an Atlas-Sentinel-relayed
bridge (`ict_equipment_device_id` required). A direct-ADMS device has no
Atlas Sentinel presence. New migration, purely additive:

- `serial_number` (string, nullable, unique) — the device's own hardware SN,
  used for direct-ADMS auth lookups.
- `connection_mode` (enum `bridge` / `adms_direct`, default `bridge`) — the
  existing GT200 row is unaffected and defaults to `bridge`.
- `ict_equipment_device_id` relaxed to **nullable** (a direct-ADMS device has
  no linked ICT equipment record).

No changes to `biometric_logs` — its existing `device_id` column already
generalizes to holding either a bridge's `device_key` or a direct device's
`serial_number`; `source` stays `api` for both live-push transports (the
distinction between "relayed via Atlas Sentinel" vs "pushed directly" is
fully recoverable from which `biometric_devices` row owns that `device_id`,
so no new enum value is needed).

## Real bug this surfaces, applies to GT200 too: fix before adding a second device

`BiometricLogController::resolve()` and the dedup/userMap logic in
`BiometricImportService` key purely on `device_employee_id`, never scoped by
`device_id`/`device_id`-equivalent. With one device this was harmless. With
two independently-numbered devices, if GT200 and FacePro2 ever assign the
same internal ID to two *different* employees, resolving one will silently
misattribute the other device's punches for that same numeric ID too. Fix,
part of this work regardless of transport:

- Scope `BiometricLogController::resolve()`'s lookup/update to the same
  `device_id` as the log being resolved, not every log with that
  `device_employee_id` across all devices.
- Scope the `userMap` resolution in `BiometricImportService::ingest()` so a
  `badge_id` match only auto-resolves logs from the device(s) that user is
  actually expected on — at minimum, don't silently cross-resolve across
  devices when a collision is detectable via the unique constraint.

## Security

- **Auth**: SN must exist in `biometric_devices` with
  `connection_mode='adms_direct'` and `is_active=true`; otherwise reject
  (403) and log the attempted SN for audit (a bare "unknown SN hit us"
  signal is useful for spotting spoofing attempts).
- **No IP allowlist** — the device's internet connection doesn't have a
  stable public IP worth pinning to; SN-allowlist + rate limiting is the
  agreed hardening level.
- **Rate limiting** — standard Laravel throttle middleware on the
  `/iclock/*` routes, generous enough for normal handshake/poll cadence but
  bounding abuse.
- **CSRF**: routes are registered outside the `web` middleware group
  (alongside the existing `/api/ict-agent/*` routes) so no CSRF token is
  expected — matches how a hardware device with no browser session works.
- **Cloudflare**: this is a new unauthenticated-by-header public endpoint.
  Cloudflare's bot-protection/challenge behavior could block a device that
  can't solve a JS challenge — needs a WAF allowlist scoped to `/iclock/*`.
  This is external coordination (Cloudflare is owned by OED's Sir Lyle, not
  this team) — Junlou will handle that outreach once there's a concrete
  endpoint to test against.

## Testing

- Feature tests for `AdmsPushController`: handshake response shape, ATTLOG
  push with a registered SN (asserts `biometric_logs` insert, `dtr_records`
  regeneration, `BiometricPunchRecorded` dispatch, literal `OK` response),
  rejection of an unregistered SN (403, no DB writes), and the
  `getrequest`/`devicecmd` polling endpoints returning a benign no-op
  response.
- Unit/feature test for the `resolve()`/dedup device-scoping fix: two
  devices sharing the same `device_employee_id` for different employees
  must not cross-resolve.
- Regression run of the existing GT200/bridge ingest tests to confirm the
  `BiometricPunchProcessor` extraction didn't change bridge-path behavior.

## Out of scope for this design

- Finishing Atlas Sentinel Plan 2 (the C# relay worker) — not needed for
  FacePro2, stays paused.
- Remote user/fingerprint management via `getrequest` command push (adding
  users to the device from the admin UI) — the endpoint will respond
  correctly to keep the device's poll loop happy, but no admin feature is
  built on top of it yet.
- The Attendance Monitoring module (separate design:
  `2026-09-15-attendance-monitoring-module-design.md`) — this design only
  covers getting FacePro2 punches into `dtr_records`.
