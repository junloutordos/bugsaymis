# iHEAT — Hazard Exposure Assessment Tool (design)

Date: 2026-12-19 · Status: awaiting approval

## Intent
DOST's standardized iHEAT tool decides whether an employee's work is **High Risk** or **Low Risk** for hazard pay. Today PSHS-CRC would collect it through a Google Form and a spreadsheet calculator. iHEAT in BugSayMis lets every employee self-evaluate, lets the Hazard Allowance Committee review (approve / return / decline), tracks status to final approval, and produces the final reports. Source: `Final Merged Hazard Exposure Assessment Tool.xlsx` ("Final SAMPLE CALCULATOR" sheet; hidden older-draft sheets ignored) and the DOST Google Form.

## Goals
- Exact DOST computation, reproducible and tested against the sheet.
- Employees of any level understand it: plain-language wizard, examples inline, status tracker to final approval, phone-friendly.
- Committee reviews with full evidence, comments per component, signed final report.
- Premium UI consistent with the Hazard Pay module (HazardShell, AppBadge, indigo-dominant, no AI-template look).

## Non-goals / anti-goals
- Does NOT write to `user_hazard_risk_levels` automatically (owner decision: wait for DOST final approval). Approved results are stored and reported only; the existing HR "record risk level" stays manual. A later, separate request may add a one-click bridge.
- No peso/hazard-pay computation here; no change to the monthly Hazard Pay statement flow.
- No sex/age collection (the Google Form asks; we do not need it — data minimisation under RA 10173).

## Computation (from the sheet)
Index = A×0.25 + B×0.25 + C×0.10 + D×0.15 + E×0.25
- A, C, D: single choice 1–5. B: seven hazard types each 1–5; score = highest. E: points = 2 per Deployment item (3 items) + 1 per Location (4), Work (4), Distance/Route (2) item; 0→1, ≤2→2, ≤4→3, ≤6→4, ≥7→5.
- **Rounded to 2 decimals first, then**: > 3.00 = High Risk, otherwise Low Risk (owner: default).
- Weights, option texts and checklist live in a rubric table (editable by `iheat.manage`, versioned). Each assessment snapshots its rubric version on submit.

## Flow
Draft → Submitted → Under review → **Approved** (final) | **Returned** (comments per component; employee edits and resubmits) | **Declined** (reason required; employee may start a new assessment in the cycle). Every transition is a timeline event, audited, and notifies the other party in-app.
- One assessment per employee per cycle; cycles (usually yearly) are opened/closed by HR.
- Roster: Plantilla employees, same roster as Hazard Pay (owner: default); widening to Casual/COS later is a roster setting, not a rebuild.
- Committee may **adjust a component score with a required reason**; both the employee-declared and committee-final scores are kept and shown. A member cannot review their own assessment.
- Approval needs the committee quorum rule already used by Hazard Pay endorsement (all linked-committee members sign off) — confirm in plan.

## What the Google Form told us
- Intro fields (name, position, status, affiliation) are already in the user profile → pre-filled, read-only; only **Specific Workstation** is asked (free text, required).
- A is a dropdown, B seven rating questions, C/D single choice, E optional checklist → same as the sheet; we use cards instead of dropdowns.
- The form's required "comments on improving the survey" becomes an optional feedback box.
- Data Privacy Act consent line → required consent checkbox before submit.
- The form's typos ("Neglibigle", "responce") are corrected; its short severity labels are expanded with the sheet's full descriptions. The linked definitions page (tinyurl) was not read; definitions come from the workbook.

## Product shape
- Name/route: **iHEAT**, `iheat.*`, one sidebar link under Human Resource (sidebar cannot nest). Tabs by role: *My Assessment* (everyone), *Review* (committee seat or `iheat.review`), *Reports*, *Rubric & Cycles* (`iheat.manage`).
- Employee: 5-step wizard (A–E) + review/consent step; autosaved draft; per-step plain-language help and examples; live "so far" panel; **status tracker** (Draft → Submitted → Under review → Final) showing who holds it, the committee comments, and the next action; optional evidence upload as base64 JSON (Cloudflare rule), stored on S3 via proxy route.
- Committee: queue with status chips and filters, detail view beside rubric text, per-component comments, Approve/Return/Decline, adjust-with-reason.
- Reports: per-employee PDF (breakdown, category, committee signatures) and consolidated roster PDF + Excel by division. mPDF with `sys_get_temp_dir()`; design is document-style, not AI-template.
- Verified at 390px phone width.

## Architecture
Additive migrations only (blue-green safe): `iheat_cycles`, `iheat_rubrics` (versioned JSON), `iheat_assessments` (answers JSON, per-component scores declared/final, index, category, status, rubric_version), `iheat_events` (timeline + comments). `App\Services\IHeat\Scorer` (pure, unit-tested incl. 3.00/3.01 boundary and the 2-point deployment rule), `IHeatWorkflowService` (transitions, authorization), thin controllers, Inertia pages under `resources/js/Pages/IHeat/`. Access reuses `hazard.access` committee-seat logic plus new permissions `iheat.view|review|manage` and seeder. New audit actions get PHRASES entries; Help Center article and sidebar guide test updated.

## Approaches considered
1. New module inside Hazard Pay's access/committee/audit machinery (**chosen**). 2. Separate module with its own committee (duplicates committee/permissions). 3. Extend the monthly statement flow (wrong cadence, tangles two flows).

## Left to the builder
Exact visual design (mockup reviewed with owner before real UI), notification wording, report layout, quorum detail, cycle-open UX.
