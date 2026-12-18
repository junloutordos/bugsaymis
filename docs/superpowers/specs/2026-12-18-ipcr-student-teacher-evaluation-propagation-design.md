# IPCR V2: student evaluation of teaching propagates into the Q rating

Status: design, awaiting approval (2026-12-18). Size: small change (one read path, one freeze column).

## Intent and why
The Core row "Satisfactory rating of teaching performance measured through the Teaching Performance
Evaluation Tool **by Students**" is today rated by hand. The Student Evaluation of Teaching Performance
(CID-17) already measures exactly that. Once CID finalizes an evaluation period, each teacher's result should
appear in the Quality (Q) cell of that row on their IPCR V2 automatically.

## Goals
- Q on the "by Students" row is filled from the finalized CID-17 result for that teacher + subject.
- It shows only when the IPCR status is Targets Approved or later; New Target, For Review and
  Returned for Revision show nothing (the cell stays empty).
- Once the IPCR is rated, the value is frozen, so a later CID re-finalize or late evaluation
  cannot change a rated or signed IPCR.

## Non-goals / anti-goals
- The "by Supervisor" row, the instructional-materials row and the old 30% student-feedback cell are untouched.
- No change to CID-17 anonymity rules; only the already-computed result score is read, never responses.
- No back-filling of IPCRs that are already rated.

## Constraints
- Additive migration only (blue-green): one nullable column.
- Match a row by success-indicator text ending "Tool by Students" (prod rows verified 2026-12-18; one Core row per
  subject, label like "Elective: Agriculture"). Not by label.
- Core row -> subject through `employee_functions.load_assignment_id` -> load assignment subject.
- Evaluation period matched to the IPCR rating period by school year and term.

## Approaches considered
- A. Live read only: simplest, but a re-finalize could change a signed IPCR.
- B. Copy into the stored Q at finalize: two triggers, goes stale.
- **C. Live, then frozen (chosen by the owner 2026-12-18).** Live read while the IPCR is Targets Approved or
  Submitted for Rating; frozen into a new nullable column when the status becomes Rated & For PMT Review.

## Design
1. Migration: `ipcr_v2_core_items.student_eval_q` (nullable decimal(3,2), `after('quality_rating')`). Holds the frozen value.
2. A service (`IpcrV2StudentEvalService`) resolves the value for a Core item: IPCR status >= Targets Approved,
   row matches the "by Students" indicator, CID period for that term is `finalized`, result exists for
   teacher + subject. Several grade-level results for one subject combine with the existing respondent-weighted mean.
   Returns null otherwise (cell stays empty).
3. Display: Employee, supervisor and PDF views show the frozen value if set, else the live value. The Q cell is read-only for this row.
4. Freeze: when the record transitions to Rated & For PMT Review (in `IpcrV2WorkflowService`), write the live
   value into `student_eval_q` for every matching row. Returned-to-Targets-Approved clears it so it re-reads live.
5. The row average uses this Q like any rated Q.

## Left to the builder / my calls (mark for review)
- Treat "finalized" as the CID period status `finalized` (not the per-teacher release). My call.
- Score scale assumed 1-5; the builder must verify against `ScoringService` and scale if not.
- Exact placement of the freeze hook and PDF wiring.

## Tests
Hidden at New Target / For Review / Returned; shown at Targets Approved; unfinalized period shows nothing;
supervisor row unaffected; frozen after rating and unchanged by a re-finalize; clears on return; multi-grade weighting.
