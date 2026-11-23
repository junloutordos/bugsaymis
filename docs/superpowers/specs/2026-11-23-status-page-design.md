# Atlas Status Page — Design

Status: DRAFT, awaiting owner approval. No code written.
Date: 2026-11-23

## 1. Intent and why

Staff, students and parents have no way to tell "Atlas is down" from "my connection is bad", and no
history of how reliable the system has been. The owner wants a public status page in the style of
status.atlassian.com: current status, per-component uptime history, incidents with updates, and
scheduled maintenance, with a premium look.

The deciding reason for the shape of this design: last Saturday (2026-11-21) the main `pshs.edu.ph` and
DOST domains went down and took the campus subdomain down with them (owner's account; the exact cause
was not investigated). The status page
must stay reachable and truthful in exactly that situation, and in a full AWS/ECS outage.

## 2. Goals / non-goals / anti-goals

Goals
- Public page with: overall banner, component list, 90-day uptime bars, response-time chart,
  active + past incidents with timelines, scheduled maintenance.
- Uptime comes from probes **outside** the MIS, never from the MIS reporting on itself.
- Reachable when `pshs.edu.ph` DNS, Cloudflare, ECS, RDS or Redis is down.
- Admins post incidents/maintenance from inside the MIS.
- Premium, mobile-ready UI (verified at 390px), light + dark.

Non-goals (v1)
- No third-party status product. No SMS. No per-user or per-student status.
- No public login. No email subscriptions in v1 (Phase 2).
- No multi-tenant or per-edition pages.

Anti-goals (would make it a failure even if it "works")
- Showing green while the system is down (false green).
- Leaking internals: hostnames, error text, versions, counts, student data.
- Making the status page itself depend on the thing it reports on.

## 3. Constraints (from the codebase and conversation)

- DNS for `pshs.edu.ph` is hosted by DOST; Cloudflare is a partial (CNAME) setup. We cannot depend on it.
- Owner controls `bugsaymis.online` (Crazy Domains DNS; formerly used for the on-prem Atlas server).
- Prod = single ECS container; Cloudflare WAF in front; nginx rate limit 60 req/min on PHP.
- Existing: `/health` (public, static OK), `/_status` (auth only, DB/Redis/queue/disk),
  Atlas WatchTower (telemetry, permission-gated), OpenTofu IaC repo, Tokyo (ap-northeast-1) DR region.
- Migrations must be additive (blue-green). Permissions follow `module.submodule.action`.
- Secrets in SSM/Secrets Manager only. Files in S3, never `disk('public')`.
- UI: no gradient text / glass badges / blobs; status colors only for real status; Atlas blue palette.

## 4. Approaches considered

| | Approach | Verdict |
|---|---|---|
| A | Page + probes inside the MIS | Rejected: page and history vanish during an outage; self-reported uptime. |
| B1 | Cloudflare Worker serving `mis.crc.pshs.edu.ph/status` | Rejected as primary: dies with DOST DNS; needs DOST/Cloudflare access. |
| B2 | Independent static page on `bugsaymis.online` hosted on AWS, MIS is the admin side | **Chosen** (owner agreed to use `bugsaymis.online`). |
| C | Third-party (Better Stack, Uptime Kuma) | Rejected: less control of look, data and RBAC. |

Mask question: `mis.crc.pshs.edu.ph/status` can only be a **redirect** to the independent page
(Laravel route, works while the MIS is up). A true mask needs the Cloudflare Worker and still dies with
DOST DNS, so it is out of scope. Links and bookmarks use the `bugsaymis.online` address.

## 5. Architecture (decided)

```
  Tokyo Lambda prober (EventBridge, 1/min)
     ├─ HTTPS /health (web up?)             ┐
     ├─ HTTPS /_probe (deep, secret header) │  results → DynamoDB (per-minute, TTL ~120d)
     ├─ DNS resolve of the MIS hostname     │  aggregator → status.json + history.json
     ├─ TLS cert validity/expiry            ┘      → S3 (private) → CloudFront → status page
     └─ Soketi / AtlasGo API endpoints

  MIS admin (Laravel) ── incidents, maintenance, components ──► publishes incidents.json to same S3
  Static page (Vue 3 + Tailwind, separate Vite build) reads the JSON files only
```

Key decisions
- **Hosting:** S3 (private, CloudFront OAC) + CloudFront, in a bucket separate from `crcmis-mis-storage`.
  ACM certificate must be in us-east-1. Defined in the OpenTofu repo.
- **DNS:** at Crazy Domains, only two records on the `status` subdomain: one ACM validation CNAME and one
  CNAME to the CloudFront distribution. No other record on the domain is touched (old on-prem records
  are left alone; they should be reviewed for stale IPs separately).
- **Prober independence:** runs in Tokyo, a different region and account path from the web stack; a second
  probe location is a later hardening, not v1.
- **Flap control:** a component changes state only after 2 consecutive failed minutes (retry inside the
  invocation first).
- **Cause separation:** "domain/DNS unreachable" is recorded as its own cause, distinct from "app down",
  so a DOST outage is not blamed on Atlas.
- **Auto-incidents:** when the prober confirms an outage with the MIS unreachable, it opens a generic
  "Investigating" incident itself and closes it on recovery. Humans add wording later.
- **Break-glass:** because the MIS cannot be used to post during an outage, a documented script
  (write an override JSON to the bucket) lets the owner post a message when the MIS is down.
- **Deep probe endpoint** `/_probe`: public route, requires a secret header (SSM), throttled, returns
  only per-component ok/degraded/fail with no detail. The Cloudflare WAF needs a skip rule for the
  prober or it will be blocked (same class of problem as multipart uploads).
- **DB-down buffering:** the prober, not the app, is the source of truth, so a database outage does not
  lose uptime data.

## 6. Components shown (initial list, builder to confirm against real endpoints)

Atlas Web (MIS) · Sign-in (Google + MFA) · Student & Parent Portal · AtlasGo mobile API ·
Real-time chat/notifications (Soketi) · Email delivery · Document & PDF generation ·
Biometric attendance sync · File storage · Dyna assistant.
Only components with a real external check are shown. A component with no honest probe is left off
rather than shown green.

## 7. Uptime rules (my call, owner may change)

- A minute with a confirmed major outage counts as fully down; degraded counts as up but marks the day
  amber; maintenance windows are shown blue and excluded from the percentage.
- 90-day bar: one segment per day (Asia/Manila), tooltip with uptime %, incident links.
- Overall uptime shown per component for 30/90 days.

## 8. UX

- Header with Atlas logo, overall banner ("All systems operational" / "Partial outage" / "Major outage"),
  last-updated time in PHT, plus a link back to the MIS.
- Component groups, expandable, status dot + text (not color only, for accessibility).
- 90-day bars, 24h/7d/30d response-time line, active incident card with update timeline,
  upcoming maintenance, past incidents (14 days, "view history" for older), Atom feed + JSON.
- Light/dark, 390px first, `en-PH` dates, no gradient text, no glass cards, navy text, Atlas blue accent.
- Visual build uses the `frontend-design` skill and is shown to the owner in the browser before it is final.

## 9. MIS admin side

- New tables (additive only): `status_components`, `status_incidents`, `status_incident_updates`,
  `status_maintenances`.
- Permissions: `status.view`, `status.manage` (seeder added); Administrator bypasses as usual.
- Inertia pages under the admin layout; thin controller, `StatusPublisher` service writes the JSON to S3
  and invalidates the CloudFront path. Audit-log entries for every post (new action codes need PHRASES entries).
- `GET /status` on the MIS redirects to the independent page.
- MIS login page, AtlasGo and announcement emails link to the independent address.

## 10. Phasing

0. Infra (OpenTofu): bucket, CloudFront, ACM, Lambda prober, DynamoDB, aggregator; two Crazy Domains records.
1. Static page with real data (MVP, read-only, auto-incidents).
2. MIS admin: incidents, maintenance, components, publishing, break-glass script.
3. Polish + Atom feed + history archive; redirect and links in login/AtlasGo/emails; staff announcement.
4. (Later) email subscriptions via SES; second probe location.

Each phase is deployable on its own. Nothing is pushed or deployed without the owner saying so.

## 11. Risks

- Prober false positives from WAF/rate limits → skip rule + secret header + 2-minute confirmation.
- Cost: ~43k Lambda invocations/month plus small DynamoDB/S3/CloudFront; expected small, to be confirmed
  with the AWS pricing tools before Phase 0 is built.
- Crazy Domains domain expiry: if `bugsaymis.online` lapses, the status page disappears. Confirm the
  renewal date and enable auto-renew before relying on it.
- Public disclosure: wording of incidents is human-reviewed; auto-incident text is generic.

## 12. Left to the builder

Exact probe endpoints and thresholds, component inventory against real routes, JSON schemas,
response-time bucket sizes, Atom feed format, Tailwind component structure.

## 13. Open items for the owner

1. Approve this design.
2. Choose the subdomain name (proposal: `status.bugsaymis.online`).
3. Check `bugsaymis.online` renewal date / auto-renew in Crazy Domains.
4. Confirm the Cloudflare WAF skip rule for the prober can be added (DOST/Sir Lyle, or confirm whether
   your account can edit WAF rules).
