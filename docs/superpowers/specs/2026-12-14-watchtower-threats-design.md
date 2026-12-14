# Live Access: threat signals, phases 1 and 2 (approved 2026-12-14)

Shows what was refused or flagged. Never claims an attack on guesswork. Nothing is blocked by this feature.

- **Sources:** web server access log in CloudWatch (rate limits, hidden-file probes, 403s; last hour), sign-in
  code and passkey failures from the audit log (last hour), GuardDuty findings severity >= 4 (7 days, samples
  and archived left out). Cloudflare events are phase 3 and need a read-only token from the OED.
- **Level:** quiet / watch / alert, or "partial view" when a source cannot be read. The campus network never
  goes past watch. A few wrong codes stay quiet.
- **Location:** country only (`cc=` added to the nginx access log). Query strings are never shown.
- **Access:** new permission `atlas.watchtower.security` (Administrator only until granted). Viewing is audited hourly.
- **UI:** Threats switch: banner with level and last-hour bars, event list, world view with arcs to Singapore,
  red "turned away" traffic in Cloud flow.

**Before it can read AWS in production:** attach `2026-12-14-watchtower-threats-iam.json` to `crcmisECSTaskRole`
(log reading as well as GuardDuty). Without it the panel says "not readable".

Phase 3 (not built): Cloudflare firewall events.
