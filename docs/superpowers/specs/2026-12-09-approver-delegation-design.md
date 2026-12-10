# Delegation of Approval Authority (Special Order backed) — Design

Status: design approved by the owner in conversation on 2026-12-09; this document is the written record. Implementation plan comes next.

## Intent and why

When an approver (Unit Head, Academic Unit Head, Division Chief, GSU Head, FAD Chief and other approvers) is on leave or otherwise unavailable, someone else must be able to approve in their stead so operations continue. In the Philippine public-service setting that authority is conferred by a **Special Order (SO)**, so the system must make the SO the evidence for the delegation, keep a full audit trail, and show everywhere that a decision was made "for" someone "by virtue of" an SO.

## Goals

- An approver (or their secretary/HR) files a **Delegation of Authority request** naming a delegate, a period, and the approved SO.
- The SO is evidenced by either tagging a released **Issuance** (Official Issuances module) or uploading a scan.
- An **Administrator** approves or returns the request. Approval puts a delegation in force; it expires on its end date; the Administrator can revoke it any time.
- While in force the delegate has the approver's **whole approval scope**, using their own account, PIN and signature, tagged "for X · SO No.".
- The delegate's own work is never interrupted (no account switching).
- Complete audit trail: every request step, and every action taken under a delegation (ledger), exportable.
- Premium, phone-ready UI in the Atlas brand blue.

## Non-goals / anti-goals

- No impersonation or account switching (the existing Proxy feature is not used). A delegate never becomes the approver.
- No self-service activation: nothing takes effect without Administrator approval and an SO.
- No open-ended delegations: an end date is mandatory.
- Not transitive: if A delegates to B and B to C, C does not get A's authority.
- The existing four-module delegation (Class Records, ILA, WAT, Homeroom Attendance) keeps working unchanged and is not merged into this flow.
- Phase 1 does not change how any module decides who the approver is; wiring modules is Phase 2/3.

## Constraints (from the codebase)

- About 25 approval types appear in `ApprovalInboxService`; each decides the approver differently (`division_chief_id`, `HR\UnitHead`, academic unit headship, role names, permissions). Delegation must be wired module by module.
- `AccessDelegation` + `DelegationService` already model "delegate covers delegator", keep the delegate's identity, are non-transitive and audited; signatures already carry `on_behalf_of` metadata. We extend them rather than replace them.
- Files: base64 data URI in a JSON body (Cloudflare WAF blocks multipart); private S3 via `Storage::disk('s3')`, served through a proxy route.
- Migrations must be additive/backward-compatible (blue-green).
- Plain JS Vue 3 + Inertia, Tailwind. In this repo Tailwind's `indigo` scale is the **Atlas brand blue**; use it, no purple/violet, no gradient text, glass badges or decorative blobs. New UI must work at 390px.
- Sensitive writes use `mfa.fresh` (Administrator approve/revoke).

## Approaches considered

1. **Central "acting authority" helper wired into each approval check (chosen).** Delegate stays themselves; each stage learns "or acts for X". Precise and auditable; larger surface, so it ships in phases.
2. Temporarily grant the delegate the approver's role/permissions. Misses identity-based approvals and loses "who really acted". Rejected.
3. Global "act as" hat that rewrites identity (impersonation). Breaks accountability, which is the point of an SO. Rejected.

## Design

### Workflow (request → delegation)

States: `pending_acceptance` → `pending_review` → `approved` | `returned` | `rejected`; plus `cancelled`, `revoked`, `expired`.

1. **File.** The approver, or their secretary/HR (permission `delegation.request.file_for_others`), files: delegator (an eligible approver), delegate (active employee, not the delegator), start date, **end date (required)**, reason, SO evidence, and the optional switch *Pause the approver's own approvals during this period* (default **off**; owner may later make it default-on for leave — my call to ship off).
2. **Delegate accepts** (or declines with a reason) from a notice; acceptance is recorded with time.
3. **Administrator reviews** in the Approvals Inbox ("Delegation requests") with the SO viewer beside the facts; approves (MFA step-up) or returns with a required reason.
4. **Approval creates the delegation**: an `access_delegations` row of kind `approvals`, linked to the request. It is in force from the start date and expires automatically after the end date (the existing `inForce()` scope already date-bounds it; a daily command also marks it `expired`, audits, and notifies).
5. **Revoke.** The Administrator can end it at any time with a reason; effect is on the next request.

Rules: delegator ≠ delegate; delegator not an Administrator; both active; one active (or scheduled, overlapping) approvals delegation per delegator at a time; start ≥ today; end ≥ start. Delegating requires the delegator to actually hold approval capacity (see Eligibility).

### Special Order evidence

- `so_source = issuance`: pick from released Issuances of the Special Order type (search by number/title/date); number, title, date are copied (snapshotted) onto the request and the Issuance id is linked, with its QR verification link shown.
- `so_source = upload`: scan as PDF/JPG/PNG up to 10 MB, sent as base64 JSON, stored at `delegation-so/{year}/{request_no}-{hash}.{ext}` on private S3, served via a permission-checked proxy route (delegator, delegate, filer, Administrators, audit viewers). Requires SO number and SO date typed by the filer.
- The Administrator sees the SO inline before deciding. The SO number appears everywhere the delegation is shown.
- Setup step: confirm or create a "Special Order" `IssuanceType` in prod (cannot verify from here).

### Authority model (capacities)

- New `ApprovalAuthority` service on top of `DelegationService`: `actingForIds(User)` (delegators whose approvals delegation is in force for this user), `capacityFor(User $actor, int $approverId)` returning `own` or `delegated(delegation)`, with these rules:
  - Own authority always wins; delegation is used only when it is the sole source of authority for an item.
  - Never delegated: the delegate's own requests/records (a request filed by the delegate escalates as today), SALN and other personal filings, the approval/revocation of delegations themselves, and a short non-delegable list confirmed in the Phase 1 audit (e.g. payroll PIN certification steps).
  - Not transitive.
  - If *pause* is on, the delegator's own approvals are suspended for the period (their items route only to the delegate); otherwise both can act and the first decision wins ("Already decided by X for Y").
- **Inbox:** two sections, *My approvals* and *Delegated to me* (tagged name + SO). No toggle; both always visible.
- **Action dialog:** when acting under delegation, the Approve/Return/Sign dialog shows "You are approving as {delegate} — acting for {delegator} · By virtue of SO No. … · until …". Own items show nothing extra.
- **Stamping:** signature metadata gains `delegation_id`, `so_number` alongside the existing `on_behalf_of`/`on_behalf_of_name`; printed signature lines read "{delegate}, for {delegator} · SO {no}".

### Audit trail

- `AuditLogger` entries for every event: `delegation.request_filed|accepted|declined|returned|approved|rejected|cancelled|revoked|expired`, with SO reference.
- `delegation_request_events` is the human-readable timeline shown in the UI.
- `delegation_actions` is the **ledger**: one row per action taken under a delegation (delegation, delegate, delegator, action, subject type/id/label, stage, time). It powers the "what was decided under this SO" view and the PDF/Excel export, and is also surfaced in the existing Signature Activity.
- Notices (in-app + Atlas Blue email) to delegator, delegate and Administrators at each state change, and an expiry warning 3 days before the end date.

### Data (all additive)

- `delegation_requests`: id, request_no (`DOA-YYYY-NNNN`), delegator_id, delegate_id, filed_by, starts_on, ends_on, reason, pause_delegator, so_source, so_issuance_id, so_number, so_date, so_title, so_file_path/name/mime/size, status, delegate_responded_at, delegate_response_note, decided_by, decided_at, decision_note, delegation_id, timestamps.
- `delegation_request_events`: request_id, actor_id, event, note, meta json, created_at.
- `delegation_actions`: ledger as above, indexed by delegation and by delegate.
- `access_delegations`: nullable `kind` (default `module`), `request_id`, `so_number`, `pause_delegator`; new module key `approvals` is deliberately **not** offered in the existing Administrator "create module delegation" form, so approvals delegation cannot bypass the request/SO flow.
- Permissions: `delegation.request.file_for_others` (secretary/HR); filing for yourself needs only approver eligibility; deciding/revoking is the Administrator role with `mfa.fresh`.

### Eligibility

An employee may delegate if they hold approval capacity: Division Chief (`division_chief_id`), Unit Head (`HR\UnitHead`), Academic Unit Head, or a configured list of approver roles (`config/rbac.php`; the exact role list is confirmed in the Phase 1 audit). Delegates: any active employee account.

### UI / UX (Atlas blue, minimal, 390px-ready)

- New page **Delegation of Authority** (Approvals area of the sidebar) with *Outgoing* and *Incoming* cards, each with a status stepper (Filed → Accepted → Approved → In force → Ended), SO chip, period, and actions.
- **Request wizard**, three steps: (1) who and when (delegate picker, dates, optional pause switch); (2) Special Order (tab "Tag from Issuances" with search list, tab "Upload scan" with drag-drop and preview, SO number/date); (3) review and submit.
- **Administrator review**: queue tab in the Approvals Inbox; detail view with SO viewer beside the facts and Approve/Return.
- **Delegate view**: banner "Acting for {name} until {date} · SO {no}", Inbox *Delegated to me* section, SO and ledger on the delegation detail.
- Delegation detail: timeline, ledger table, export PDF/Excel.
- Reuse existing App* components (AppModal, AppTabs, AppBadge, AppCard, AppButton); no new visual language.

## Phases

1. **Foundation, workflow, audit, UI.** Migrations; models; `DelegationRequestService`, `ApprovalAuthority`; SO upload/proxy and Issuance tagging; wizard, Administrator review, delegation detail, notices, expiry command, ledger and exports; plus the **audit matrix of all approval flows** (how each decides the approver, whether delegable, where to hook).
2. **High-volume flows + Inbox sections.** Leave, gate pass, DTR, IT/vehicle/facility/work/service requests, Inbox "Delegated to me", dialog capacity line, signature stamping.
3. **Remaining flows.** IPCR/PMS, class schedules, ALP, SCM and the rest, per the matrix.

Each phase ships separately with tests; the request/approve flow is usable after Phase 1 but delegated authority only takes effect in flows wired in Phase 2/3 (the UI must say which modules currently honour delegation).

## Testing

Service tests for every state transition and rule (overlap, non-transitive, expiry, pause, own-authority-wins, requester-escalation); feature tests for upload/proxy permissions, Administrator MFA step-up, audit rows and ledger writes; Inbox tests for the two sections; one wiring test per module wired. Run phpunit one process at a time on the private DB; verify UI at desktop and 390px.

## Left to the builder

Exact non-delegable list and eligible-role list (from the Phase 1 audit, to be confirmed with the owner); notice wording; table/column naming details; export layouts.

## Calls I made (owner can override)

- Pause-approver's-own-approvals switch ships **off** by default.
- One in-force/scheduled approvals delegation per delegator at a time.
- SO upload limit 10 MB, PDF/JPG/PNG.
- The existing four-module delegation stays separate.
- Expiry warning 3 days before end.
