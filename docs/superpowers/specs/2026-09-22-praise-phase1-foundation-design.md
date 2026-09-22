# PRAISE Rewards & Recognition — Phase 1: Foundation + Simple Award Types

**Status:** Draft for review
**Author:** Claude (session `session_01Gy4vWECfLDAtSVZLqPrSfZ`), with Junlou Tordos
**Date:** 2026-09-22
**Source documents:**
- `PSHSS FAM 4.9 Rewards and Recognition V2_Rev1.pdf` (QMS manual, Version 2, Revision 1, effective 2026-05-08)
- Official forms 1, 2, 4, 5, 6, 10, 11, 12 (`~/Downloads/Rewards and Recognition/Forms/`)
- `2026 PSHS-CRC PRAISE Tabulation Sheet` (actual campus practice)

## 1. Context

BugSayMis already has a partially built Rewards & Recognition (PRAISE) module: a generic
`RewardType` → `RewardNomination` → `RewardEvaluation` → `RewardApproval` → `Reward` pipeline,
plus a fully working, form-accurate Gantimpala Agad (instant/spot recognition) sub-module with
its own tables, workflow, and PDF.

The generic pipeline, however, has never been populated with a real award type, has no
structured/weighted criteria (just a free-text `criteria` column), no multi-rater scoring
(a `criterion_scores` JSON column exists but is unused by any UI), no campus/system tier
concept, and no committee-membership model — approvals are checked against a role-based
permission (`rewards.approve`) rather than actual seated PRAISE Committee members. It also has
five real defects (see §6).

This is Phase 1 of a 4-phase project to bring the module in line with the QMS manual and make
it usable with the manual's official forms. Phase 1 replaces the generic pipeline with a
structured engine and implements the 8 award types that don't require multi-rater rubric
scoring or specialized domain data. Phases 2–4 (specialized awards, in-app surveys,
system-level tier + appeals + annual reporting) are out of scope here and will each get their
own spec.

**What stays untouched:** Gantimpala Agad (`gantimpala_nominations`, its controllers, kiosk,
and PDF) is not touched by this phase — it already matches Form 4 correctly.

## 2. Goals

- Replace the free-text `RewardType`/`RewardNomination` pipeline with a structured,
  weighted-criteria engine that can express every award type in the manual (this phase seeds
  8 of them; later phases add the rest onto the same engine).
- Implement the 8 non-specialized, campus-level award types with official-form-accurate
  nomination UI and PDF output.
- Introduce a real PRAISE Committee membership model so evaluation/approval actions are
  attributable to actual seated members, per manual Sec. 7.1.
- Automate qualification checks (Sec. 9 of the manual) from existing HR data where possible.
- Fix the 5 concrete defects found in the current pipeline (§6) as part of the rebuild.

## 3. Non-goals (deferred to later phases)

- Sinagtala STI (Patents/Innovations), Publication, Research Impact, Community Impact,
  KaGADlingan — these need multi-rater rubric scoring and specialized extra fields (Phase 2).
- In-app survey/feedback collection to replace "GForm Survey"-sourced criteria (Phase 3).
- System-level PRAISE Committee workflow, appeals process, and the annual report to the
  Executive Director (Phase 4).
- Any change to Gantimpala Agad.

## 4. Data model

### 4.1 `praise_award_types` (replaces `reward_types`)

| Column | Type | Notes |
|---|---|---|
| id | bigint PK | |
| code | string, unique | e.g. `OUTSTANDING-L1`, `TOP-RATED-TEACHER` |
| name | string | Display name, matches official form title |
| official_form_no | string, nullable | e.g. "Nomination Form 1" — for the PDF footer/header |
| level | enum('campus','system') | Phase 1 seeds `campus` only |
| category | enum('individual','team') | |
| scoring_mode | enum('scored','eligibility_only') | Loyalty/Service/Best-Org-Unit are `eligibility_only` — no evaluation cascade |
| min_years_employed | unsignedTinyInteger, nullable | Qualification rule input |
| min_vs_rating_periods | unsignedTinyInteger, nullable | e.g. 2 — "VS for last 2 successive periods" |
| requires_clearance | boolean, default true | No pending admin/criminal case |
| campus_cash_prize_max | decimal(10,2), nullable | Manual: ≤₱10,000 for campus level |
| campus_incentive_note | string, nullable | e.g. "certificate or plaque" |
| is_active | boolean, default true | |
| created_by | FK users, nullable | |
| timestamps, softDeletes | | |

### 4.2 `praise_award_criteria`

| Column | Type | Notes |
|---|---|---|
| id | bigint PK | |
| award_type_id | FK praise_award_types, cascade | |
| label | string | e.g. "Significant Achievement/s for the Last Year" |
| description | text, nullable | Form's guidance text, shown to nominator/evaluator |
| weight | decimal(5,2) | Percent, all criteria for an award type sum to 100 |
| sort_order | unsignedSmallInteger | Display/PDF order |
| sub_criteria | json, nullable | For nested breakdowns (e.g. Level 2 Non-Teaching's Work Competence); Phase 1 uses this only where the manual already nests (none of the 8 simple types actually need it — reserved for Phase 2's Teaching Excellence) |
| timestamps | | |

### 4.3 `praise_nominations` (replaces `reward_nominations`)

| Column | Type | Notes |
|---|---|---|
| id | bigint PK | |
| award_type_id | FK praise_award_types, cascade | |
| level | enum('campus','system') | Denormalized from award type at submission time (needed once Phase 4 allows forwarding) |
| nominee_id | FK users, cascade | |
| nominated_by | FK users, cascade | |
| team_members | json, nullable | For `category = team` awards (Best Org. Unit) |
| narrative_fields | json | The criterion narrative text the nominee/nominator writes per criterion (keyed by `praise_award_criteria.id`) |
| supporting_documents | json, nullable | Same base64→S3 pattern as today |
| qualification_snapshot | json | Result of the auto-check at submission time: `{years_employed: 3, vs_rating_ok: true, clearance_ok: true, cash_advance_attested: true}` |
| status | enum('draft','submitted','screened_pass','screened_fail','under_evaluation','evaluated','approved','rejected','awarded') | See §5 |
| period | string, nullable | Free text, e.g. "CY 2026" |
| remarks | text, nullable | |
| pdf_path | string, nullable | |
| timestamps, softDeletes | | |

### 4.4 `praise_criterion_scores`

| Column | Type | Notes |
|---|---|---|
| id | bigint PK | |
| nomination_id | FK praise_nominations, cascade | |
| criterion_id | FK praise_award_criteria, cascade | |
| rater_id | FK users, cascade | For Phase 1's committee-scored awards, the rater is a committee member; multi-rater averaging is a Phase 2 concern but the column supports it now |
| score | decimal(5,2) | Raw score, 0–100 scale per criterion (not pre-weighted) |
| remarks | text, nullable | |
| timestamps | | |
| unique(nomination_id, criterion_id, rater_id) | | |

Weighted total is computed, not stored: `SUM(avg(score per criterion) * weight / 100)` — this
also replaces the manual's paper tabulation sheet math.

### 4.5 `praise_committee_members`

| Column | Type | Notes |
|---|---|---|
| id | bigint PK | |
| user_id | FK users, cascade | |
| level | enum('campus','system') | Phase 1 seeds `campus` only |
| seat | string | e.g. "Campus Director", "Head, HR Unit", "Head, Budget and Finance", "Employees' Association Rep", "Head, Curriculum and Instruction" — per manual Sec. 7.1.2 |
| is_chairperson | boolean, default false | |
| is_secretariat | boolean, default false | HRMO seat, per manual Sec. 6.1 |
| active_from / active_until | date, nullable | Committee terms change; keep history instead of overwriting |
| timestamps | | |

Evaluation and approval actions in Phase 1 check membership here (must be an active committee
member at the relevant level) in addition to the existing `rewards.evaluate`/`rewards.approve`
permissions — both must pass. This makes the manual's "PRAISE Committee" a real, seatable
group instead of an implicit permission grant.

### 4.6 Unchanged tables

`rewards` (incentive record) and `recognition_logs` (audit trail) keep their current shape;
`praise_nominations.id` replaces `reward_nominations.id` as their FK target. Gantimpala's
tables are untouched.

### 4.7 Migration approach

Per the project's blue-green migration discipline: `reward_types`, `reward_nominations`,
`reward_evaluations`, `reward_approvals` have never been seeded/used with real data (confirmed
in the codebase audit — zero `RewardType` rows exist in any seeder), so this phase **drops and
replaces** them outright rather than expand/contract migrating live data. `rewards` and
`recognition_logs` get an additive migration changing their FK target column
(`nomination_id`) to point at `praise_nominations` — since there's no production data in these
tables either (they're FK-dependent on the never-populated nomination pipeline), this is a
straight column/FK swap, not a data migration.

## 5. Workflow

```
draft → submitted → screened_pass ─┬→ under_evaluation → evaluated → approved → awarded
                    screened_fail ─┘        │                        └→ rejected
                                             └─(eligibility_only awards skip scoring)─→ evaluated
```

- **draft → submitted**: nominator completes the form; `qualification_snapshot` computed and
  attached at this transition (see §5.1). Submission is allowed even if a check fails — the
  snapshot just carries the failure forward for the screener to see.
- **submitted → screened_pass/screened_fail**: an HRM Officer (`rewards.evaluate` permission,
  no committee-seat requirement — this mirrors the manual's Sec. 11 step 3, "HRM
  Officer/Assistant prepares the annual list... and required documents for evaluation") checks
  completeness and qualifications. Fail = terminal (`rejected`-equivalent, but kept as a
  distinct status so it's clear it never reached the committee).
- **screened_pass → under_evaluation → evaluated**: campus PRAISE Committee members
  (`praise_committee_members` at `level=campus`, plus `rewards.evaluate`) submit
  `praise_criterion_scores`. `scoring_mode = eligibility_only` awards skip straight from
  `screened_pass` to `evaluated` with no scores required. Configurable quorum
  (`min_evaluators` on the award type, default 1 for Phase 1's committee-scored simple awards)
  gates the `evaluated` transition — this fixes the current single-evaluator auto-advance bug.
- **evaluated → approved/rejected**: Campus Director (or authorized rep) decision, checked
  against `praise_committee_members` with `is_chairperson = true` at campus level, per manual
  Sec. 11 step 6. This replaces the current two-untracked-levels approval model; Phase 1 has
  exactly one campus-level decision point (System-level escalation is Phase 4).
- **approved → awarded**: HR records the actual incentive (`rewards` table), same as today.

### 5.1 Qualification auto-check

At `draft → submitted`, compute and freeze into `qualification_snapshot`:

- `years_employed`: earliest `service_from` across the employee's `hr_service_record_entries`
  rows where `credited_as_government_service = true`, vs.
  `praise_award_types.min_years_employed`. This is the same source of truth the PDS/Service
  Record module already uses, so it stays consistent with what HR sees elsewhere.
- `vs_rating_ok`: last N rating periods from existing IPCR/PMS rating history ≥ "Very
  Satisfactory", N = `min_vs_rating_periods`.
- `clearance_ok`: no active/pending record in the existing discipline module for this
  employee, if `requires_clearance`.
- `cash_advance_attested`: boolean checkbox the nominator ticks (no system source exists for
  unliquidated cash advances — stays manual attestation, matching the paper form).

The snapshot is informational at screening, not a hard gate — the officer can still forward a
failing nominee with a documented reason (manual doesn't say auto-reject, just "validates
qualifications").

## 6. Defects fixed as part of this rebuild

Found during the codebase audit; fixed by construction in the new pipeline rather than
patched in the old one (which is being replaced):

1. `RewardEvaluationController::panel()` — the `stage` query param always resolves the same
   filter regardless of value, so "final stage" nominations never surface differently from
   "screening stage" ones. New pipeline uses explicit `status` values instead of a `stage`
   param.
2. A single evaluator's submitted score immediately advances a nomination past evaluation
   with no quorum. New pipeline adds `min_evaluators` per award type and only transitions to
   `evaluated` once met.
3. `RewardApprovalController` has no sequencing between "committee" and "head_of_office"
   levels — head-of-office can approve with no committee decision on record. New pipeline has
   one decision point checked against actual chairperson membership, removing the ambiguous
   two-level model entirely for Phase 1's scope.
4. Gantimpala's `endorse()`/`decide()` have no prior-status guard, allowing flip-flopping —
   **not fixed here** (out of scope, Gantimpala untouched), but noted for a future
   Gantimpala-specific pass if the user wants it.
5. `RewardNominationController::myNominations()` has no explicit `authorize()` call. New
   pipeline's equivalent action gets one (implicit `auth` middleware isn't sufficient on its
   own for a page listing sensitive nomination data).

## 7. Permissions

Extends the existing `rewards.*` namespace (kept for continuity with Gantimpala, which shares
it):

- `rewards.nominate` — unchanged.
- `rewards.evaluate` — unchanged in name; now additionally requires a `praise_committee_members`
  seat for the scoring step (screening still only needs the permission, per manual Sec. 11).
- `rewards.approve` — unchanged in name; now requires `is_chairperson = true` membership.
- `rewards.manage` — unchanged; also governs award-type/criteria configuration.
- `rewards.committee.manage` — **new**; configure committee membership/seats (HR/Admin only).

## 8. PDF generation

One shared Blade layout (header block, photo box, Yes/No attachment checklist, signature
block, form-code footer) parameterized per award type, following the exact pattern already
proven in `GantimpalaPdfService`/`resources/views/rewards/gantimpala/pdf.blade.php`:
mPDF + S3 storage + QR code linking back to the nomination's `show` page. Each award type's
criteria table is a Blade partial since column layout varies slightly (e.g. Level 2
Non-Teaching has 5 scored rows vs. Cost-Economy's 2), but the surrounding chrome is identical
across all 8 forms in this phase.

## 9. Frontend

One dedicated nomination Vue form per award type under `resources/js/Pages/Rewards/Praise/`,
matching each official form's field layout and order exactly (photo upload via the existing
base64 pattern, attachment checklist, per-criterion narrative textareas with the form's
guidance text shown inline). A shared evaluation panel and approval screen work generically off
`praise_award_criteria` so they don't need one Vue file per award type — only the nomination
form needs to be form-specific, since that's what nominators compare against the printed
original.

## 10. Testing approach

TDD per project convention (`superpowers:test-driven-development`): model/service tests for
the qualification-check computation, the weighted-score aggregation, and each workflow
transition's guard conditions (quorum, chairperson-only approval, committee-seat requirement);
feature tests per controller action mirroring the existing `tests/Feature/HR/*` style already
in this repo. PDF generation tested via existing `GantimpalaPdfService` test patterns if any
exist, otherwise a smoke test asserting a non-empty PDF is produced and stored to S3.

## 11. Open items for Phase 2+ (not blocking Phase 1)

- Multi-rater averaging UI (Phase 1's schema supports multiple raters per criterion via the
  `rater_id` column, but Phase 1's 8 award types are single-committee-scored, so the
  evaluation UI doesn't need a "5 raters" view yet — that's built in Phase 2 for STI
  Innovations).
- `sub_criteria` JSON on `praise_award_criteria` is reserved for Phase 2's nested Teaching
  Excellence formulas; not populated by Phase 1's seed data.
- System-level forwarding (`level` column exists on both award types and nominations, but no
  UI/workflow uses it yet — Phase 4).
