# PRAISE Rewards & Recognition — Phase 2: Specialized Awards

**Status:** Draft for review
**Author:** Claude (session `session_01Gy4vWECfLDAtSVZLqPrSfZ`), with Junlou Tordos
**Date:** 2026-09-23
**Source documents:**
- `PSHSS FAM 4.9 Rewards and Recognition V2_Rev1.pdf` (QMS manual, Version 2, Revision 1)
- Official forms 3, 7, 8, 9, 12 (`~/Downloads/Rewards and Recognition/Forms/`)
- `2026 PSHS-CRC PRAISE Tabulation Sheet` (actual campus practice — one labeling
  discrepancy found and resolved in favor of the official form, see §3.3)
- `docs/superpowers/specs/2026-09-22-praise-phase1-foundation-design.md` (Phase 1,
  shipped — this spec builds on its schema and services)

## 1. Context

Phase 1 shipped the structured criteria/rubric engine and the 10 non-specialized
award types. This phase adds the 6 award types that need domain-specific data
capture and multi-rater rubric scoring by named subject-matter experts rather
than the general PRAISE Committee: **STI–Patents, STI–Innovations, Publication,
Research Impact, Community Impact,** and **KaGADlingan** — plus a depth upgrade
to the **Outstanding Employee Level 2 (Teaching)** award Phase 1 shipped as a
simplified flat scoring model.

Two decisions from this phase's brainstorming materially shape the design:
1. Specialist raters (end users, tech specialists, community-engagement
   experts) are modeled as a new kind of `PraiseCommitteeMember`, scoped to one
   award type, rather than a separate ad-hoc assignment mechanism — reusing
   Phase 1's membership-gated scoring path.
2. The Teaching Excellence rubric is upgraded to its full official depth now,
   not deferred — including two new scoring mechanisms (rank-normalization,
   point-lookup) it needs that nothing in Phase 1 required.

## 2. Goals

- Implement STI–Patents, STI–Innovations, Publication, Research Impact,
  Community Impact, and KaGADlingan with official-form-accurate nomination
  capture, scoring, and PDF output.
- Add award-type-scoped specialist committee seats with exact rater-composition
  enforcement where the manual specifies one (STI–Innovations' 2+2+1 mix).
- Add a `classification` scoring mode (h-index bands) for Research Impact,
  which has no weighted rubric in the official form.
- Upgrade Outstanding Employee Level 2 (Teaching) to Form 3's full nested
  rubric: rank-normalized scoring, a point-lookup table for education level,
  and a weighted multi-source average for the ethics criterion.

## 3. Award-by-award corrections from re-verification

Re-checking the official forms directly (not the campus tabulation sheet,
which has one mislabeling — see §3.3) produced three corrections to how this
phase was originally scoped:

### 3.1 STI splits into two award types, not one

Form 7 has two independent parts with different scoring: Part I (Patents,
Utility Models, Industrial Designs) has no committee rubric — eligibility
validation plus a simple achievement/impact narrative, matching Phase 1's
"simple" pattern exactly. Part II (Innovations) has the 4-criteria, 5-specialist
rubric already described in Phase 1's spec. These become **`STI-PATENTS`**
(simple, general committee) and **`STI-INNOVATIONS`** (rubric, specialist
raters).

### 3.2 Research & Community Impact splits into two award types, not one

Form 8 is the same: Part I (Research Impact) is h-index band classification
with no weighted rubric. Part II (Community Impact) has the 4-criteria,
3-specialist rubric. These become **`RESEARCH-IMPACT`** (classification, no
raters) and **`COMMUNITY-IMPACT`** (rubric, specialist raters).

### 3.3a Community Impact's weights are corrected from a source-document error

Form 8's Community Impact criteria (Impact and Sustainability 40%,
Collaboration and Resource Efficiency 20%, Scope/Duration/Alignment 15%,
Ethical Standards 15%) sum to 90, not 100 — confirmed against both the
criteria list and the scoring sheet's own `(a/15)*weight` formulas, so this
is a drafting error in the official manual itself, not a transcription
mistake here. Per an explicit decision made during this phase's brainstorming,
the weights are **normalized proportionally** (each divided by 0.90) so the
award's max score is a clean 100 while preserving the manual's relative
emphasis between criteria: **Impact and Sustainability 44.44%, Collaboration
and Resource Efficiency 22.22%, Scope/Duration/Alignment 16.67%, Ethical
Standards 16.67%**. This is documented as an explicit correction in the
seeder's comments, not a silent change — see §7.

### 3.3 The tabulation sheet mislabels Research Impact

PSHS-CRC's 2026 tabulation sheet lists "Sinagtala Research Impact Award" with
the columns "(40%) Impact and sustainability, (20%) Collaboration and resource
efficiency, (15%) Scope duration and alignment, (15%) Ethical standards" —
which is Community Impact's rubric, not Research Impact's. Form 8's actual
Research Impact section has no scoring table at all, only an h-index
eligibility check. This is treated as a spreadsheet copy-paste error in the
campus's working document; the official form is authoritative, so
`RESEARCH-IMPACT` is implemented as a classification award with no weighted
criteria.

## 4. Data model additions

### 4.1 `praise_committee_members` — two new nullable columns

| Column | Type | Notes |
|---|---|---|
| award_type_id | FK praise_award_types, nullable, cascade | When set, this seat is a specialist rater scoped to nominations of this one award type only — it does not count as a general campus/system committee seat for Phase 1's award types or any other Phase 2 award type. |
| specialist_role | string, nullable | Free-text tag matching the award type's `rater_composition` keys (e.g. `end_user`, `tech_specialist`, `ci_admin_expert`). Null for general committee members and for specialist pools with no sub-role differentiation (Community Impact's 3 raters). |

### 4.2 `praise_award_types` — two new columns

| Column | Type | Notes |
|---|---|---|
| scoring_mode | *(existing enum, extended)* | Add `'classification'` alongside `'scored'`/`'eligibility_only'`. |
| rater_composition | json, nullable | e.g. `{"end_user": 2, "tech_specialist": 2, "ci_admin_expert": 1}` for STI-Innovations. `{"community_impact_rater": 3}` for Community Impact (single undifferentiated role, still expressed as composition for a uniform quorum-check code path). Null for every Phase 1 award type and for STI-Patents/Publication/KaGADlingan (general-committee-scored, plain `min_evaluators` count as in Phase 1). |
| classification_rule | json, nullable | Only for `classification` mode. Research Impact: `{"field": "h_index", "bands": [{"min": 1, "max": 3, "label": "Emerging Researcher"}, {"min": 4, "max": 9, "label": "Established Researcher"}, {"min": 10, "max": null, "label": "Distinguished Researcher"}]}`. |

### 4.3 `praise_nominations` — one new column

| Column | Type | Notes |
|---|---|---|
| extra_fields | json, nullable | Award-specific structured data beyond the generic weighted-narrative-criteria pattern. Shape is award-type-specific (§5). Validated per award type in the controller, not by a shared schema, since each shape is genuinely different. |

### 4.4 `praise_criterion_scores` — one new column

| Column | Type | Notes |
|---|---|---|
| rater_source | string, nullable | Only used by Teaching Excellence's ethics criterion (§6.3): `'student'` or `'teacher_auh'`, identifying which side of the 60/40 blend this score belongs to. Null for every ordinary criterion score (the overwhelming majority). |

### 4.5 `praise_award_criteria.sub_criteria` — now populated

Phase 1 reserved this JSON column and left it empty. Phase 2 populates it for
Teaching Excellence's nested sub-criteria (§6) with each sub-criterion's own
label, weight-within-parent, and `scoring_method` (`'rater_average'` /
`'rank_normalized'` / `'point_lookup'` / `'weighted_source_average'`), which
`PraiseScoringService` reads to pick the right computation for that
sub-criterion.

## 5. Extra fields per award type

Each award type's `extra_fields` JSON shape, captured on its own dedicated Vue
nomination form (not Phase 1's generic one — these are genuinely different
data shapes, matching how the source forms themselves differ):

- **STI-Patents:** `invention_type` (patent/utility_model/industrial_design),
  `title`, `registration_no`, `date_issued`, `description`.
- **STI-Innovations:** `title`, `description`, `units_using`, `months_in_use`,
  `internal_development_certified` (bool attestation).
- **Publication:** `journal_title`, `issn`, `publisher`, `journal_website`,
  `year`, `volume`, `number`, `pagination`, `doi`, `authorship_role`
  (lead/co-author/senior), `abstract`, `impact_factor` (nullable),
  `quartile` (nullable), `indexed_in` (Web of Science/Scopus attestation).
- **Research Impact:** `h_index`, `google_scholar_url`.
- **Community Impact:** `project_title`, `rationale`, `major_outputs`,
  `beneficiaries_description`, `alignment_to_mission`, `duration_start`,
  `duration_end`, `is_ongoing` (bool), `funding_institutions` (array of
  `{name, amount}`), `expenses_incurred` (text), `collaborators` (array of
  `{name, role}`), `project_leader` (`{name, role}`), `project_members`
  (array of `{name, role}`), `ethical_considerations`, `risk_mitigation`.
- **KaGADlingan:** none — uses the generic weighted-narrative pattern exactly
  like Phase 1's simple awards; no extra structured fields.

## 6. Outstanding Employee Level 2 (Teaching) — full rubric

Phase 1 shipped this as 4 flat criteria (Instructional Competence 40%,
Professional/Personal Qualities 20%, Community Involvement 20%, Scholarly
Work 20%). Phase 2 replaces the seed data for this award type with the full
Form 3 structure, using `sub_criteria` on each parent criterion:

| Parent (unchanged weight) | Sub-criterion | Weight-within-100 | Method |
|---|---|---|---|
| Instructional Competence (40%) | Teaching effectiveness | 15% | `rater_average` *(manual entry — survey-sourced, see §6.4)* |
| | Teaching innovations | 15% | `rater_average` (3-rater rubric, reuses Phase 1's `praise_criterion_scores` directly — no new mechanism) |
| | Student mentoring | 10% | `rater_average` (3-rater, per form's Part I/Part II two-part average) |
| Professional/Personal Qualities (20%) | Ethics and integrity | 5% | `weighted_source_average` (§6.3) *(manual entry — survey-sourced)* |
| | Leadership | 10% | `rank_normalized` (§6.2) |
| | Professional development | 5% | `rank_normalized` |
| Community Involvement (20%) | Outreach and extension | 10% | `rank_normalized` |
| | Contributions to PSHS/Campus | 10% | `rank_normalized` |
| Scholarly Work (20%) | Level of education | 5% | `point_lookup` (§6.1) |
| | Research engagement | 5% | `rank_normalized` |
| | Published research | 5% | `rank_normalized` |
| | Awards and recognition | 5% | `rank_normalized` |

### 6.1 Point-lookup scoring

A fixed map, not configurable per award type (only Teaching Excellence uses
this): Doctorate degree = 5, ongoing doctoral studies (≥1 year in) = 4,
additional Master's degree = 3, relevant Master's degree = 2, additional
diploma/certificate = 1. The nominee/nominator selects their highest
applicable level on the nomination form (a dropdown, not auto-derived from
PDS data — PDS education records aren't structured cleanly enough to map
automatically, and this matches the project's existing pattern of manual
attestation for facts the system can't independently verify).

### 6.2 Rank-normalized scoring

`score = (nominee's raw total for this sub-criterion ÷ the highest raw total
among all Teaching Excellence nominees in the same `period`) × sub-criterion
weight`. Scoped to nominations sharing the same `award_type_id` and `period`
string (the same PRAISE cycle), matching how the manual describes comparison
"among ranked nominees." **Recomputed live on every read** (dashboard,
evaluation panel, PDF) rather than cached or frozen at approval time — per
the confirmed design decision, this always reflects the current cohort's
top scorer rather than a stale snapshot, at the cost of a nominee's displayed
score being able to shift if a later nomination in the same period scores
higher on that sub-criterion before this one is approved. A single query
(`MAX` of raw totals grouped by nomination for that sub-criterion, within the
period) computes the denominator; this is cheap enough for the tens of
nominees a single cycle realistically has.

### 6.3 Weighted multi-source average (ethics)

Two named sources blend 60/40 per the form: student ratings (≥10% of the
nominee's students that school year) at 60%, and teacher/AUH ratings
(immediate supervisor-AUH + 2 colleagues in the same academic unit) at 40%.
Each rater's `praise_criterion_scores` row for this sub-criterion carries
`rater_source = 'student'` or `'teacher_auh'`; the blended score is
`avg(student scores) × 0.60 + avg(teacher_auh scores) × 0.40`. Both sides are
**manual score entry** for Phase 2 (see §6.4) — an authorized user enters the
already-computed group average from the external survey process, tagged with
the correct `rater_source`, rather than the system collecting individual
responses.

### 6.4 Survey-sourced sub-criteria stay manual entry through Phase 2

Teaching effectiveness and ethics both rely on student/peer surveys the form
describes as an external "RATING FORM" process. Consistent with this
project's established interim pattern (Phase 1's spec explicitly deferred
in-app survey collection to Phase 3), these two sub-criteria are scored by an
authorized user (HR/committee secretariat) entering the pre-computed survey
average directly — the same `praise_criterion_scores` mechanism as any other
rater score, just sourced from an external process rather than live in-app
collection. Phase 3 replaces the *entry method* for these two sub-criteria
with live collection; it does not change their weights or blend logic, which
are fixed by the form and implemented completely in this phase.

## 7. Scoring mode summary (all 6 award types)

| Award | scoring_mode | Raters |
|---|---|---|
| STI-Patents | `scored` (2 criteria, 50/50) | General committee, `min_evaluators = 1` |
| STI-Innovations | `scored` (4 criteria, 40/25/20/15) | Specialists, `rater_composition = {end_user: 2, tech_specialist: 2, ci_admin_expert: 1}` |
| Publication | `scored` (2 criteria, 50/50) | General committee, `min_evaluators = 1` |
| Research Impact | `classification` | None — auto-classified from `extra_fields.h_index` at screening |
| Community Impact | `scored` (4 criteria, 44.44/22.22/16.67/16.67 — normalized from the manual's 40/20/15/15, see §3.3a) | Specialists, `rater_composition = {community_impact_rater: 3}` |
| KaGADlingan | `scored` (4 criteria, 30/25/20/25) | General committee, `min_evaluators = 1` (3 of 4 criteria manual-entry survey-sourced per §6.4's pattern) |

## 8. Workflow changes

### 8.1 Classification mode (Research Impact)

At `screen()`, a `screened_pass` decision on a `classification`-mode award
type computes the tier from `extra_fields` against `classification_rule`
immediately (no evaluation step), records the tier into
`qualification_snapshot['classification_tier']`, and advances straight to
`evaluated` — mirroring `eligibility_only`'s skip-to-evaluated behavior from
Phase 1, but recording a real computed outcome rather than nothing.

### 8.2 Composition-checked quorum (specialist-rated awards)

`PraiseWorkflowService::recordEvaluation()`'s quorum check is extended: when
`rater_composition` is set, advancing to `evaluated` requires that the
distinct raters who have scored every criterion satisfy the composition
exactly (e.g., at least 2 distinct raters with `specialist_role = end_user`
who scored all criteria, not just 5 raters of any mix). When
`rater_composition` is null, behavior is identical to Phase 1 (plain
`min_evaluators` count, any active committee member at that level).

### 8.3 Specialist-seat authorization for scoring

`recordEvaluation()`'s existing `isPraiseCommitteeMember($nomination->level)`
check is extended: for an award type with `rater_composition` set, the rater
must instead hold a `PraiseCommitteeMember` seat with
`award_type_id = $nomination->award_type_id` (and, where the award
differentiates roles, a `specialist_role` matching one of the award's
composition keys). General campus/system committee membership does not
qualify someone to score a specialist-rated award, and a specialist seat does
not qualify someone to score Phase 1's general awards — the two pools are
disjoint by design, matching the manual's intent that these are named
subject-matter experts, not committee generalists.

## 9. PDF and frontend

Same proven pattern as Phase 1 (`PraisePdfService` + one shared Blade layout):
each of the 6 award types gets its own Blade partial for the extra-fields
block (patents vs. publication vs. community-impact project data all render
differently), reusing the existing criteria-table partial unchanged for the
4 scored award types, and a simple classification-result block for Research
Impact instead of a scored table. Each award type gets its own dedicated Vue
nomination form (§5); the shared evaluation-panel and approval-screen Vue
pages from Phase 1 are extended (not replaced) to render `rater_composition`
progress (e.g. "1/2 end users, 2/2 tech specialists, 0/1 CI/admin expert")
instead of a plain count, and to show the live rank-normalized score for
Teaching Excellence sub-criteria.

## 10. Non-goals (deferred)

- Live in-app survey collection for §6.4's two manual-entry sub-criteria —
  Phase 3.
- System-level tier, appeals, annual reporting — Phase 4.
- Automated verification against external registries (IPOPHL for patents,
  Web of Science/Scopus for publications, Google Scholar for h-index) — stays
  manual attestation, matching Phase 1's precedent for anything the system
  can't independently verify.

## 11. Testing approach

TDD per project convention, extending Phase 1's test files rather than
duplicating setup: new `PraiseCommitteeMember` factory scenarios for
specialist seats; `PraiseScoringService` unit tests for `rank_normalized`,
`point_lookup`, and `weighted_source_average` computation; feature tests per
award type's nomination/screen/evaluate flow mirroring
`PraiseNominationTest`/`PraiseEvaluationTest`'s existing structure; a
dedicated test for composition-exact quorum enforcement (rejecting a
5th-rater submission that doesn't complete the required mix even though the
headcount is met).
