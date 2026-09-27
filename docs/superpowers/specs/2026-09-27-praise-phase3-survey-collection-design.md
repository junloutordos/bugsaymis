# PRAISE Rewards & Recognition — Phase 3: In-App Survey Collection

**Status:** Draft for review
**Author:** Claude (session continuing from Phase 1/2), with Junlou Tordos
**Date:** 2026-09-27
**Source documents:**
- `docs/superpowers/specs/2026-09-22-praise-phase1-foundation-design.md` (Phase 1, shipped)
- `docs/superpowers/specs/2026-09-23-praise-phase2-specialized-awards-design.md` (Phase 2, shipped — §6.4 explicitly deferred this work to Phase 3, and defined the two Teaching Excellence sub-criteria this phase targets)

## 1. Context

Phase 2 shipped a `manual_entry` concept for sub-criteria whose score comes from an external survey process rather than a rotating pool of committee raters: an authorized user types in a pre-computed average. This phase replaces the *entry method* for those criteria with real in-app survey distribution and collection — it does not change any criterion's weight, scoring formula, or the criteria themselves.

Two conversations during this phase's brainstorming materially shape the design:
1. **Scope was extended beyond Teaching Excellence.** The official QMS manual only defines a respondent pool for Teaching Excellence's two survey-sourced sub-criteria (Teaching Effectiveness: students; Ethics and Integrity: students + teacher/AUH). KaGADlingan's three `manual_entry` criteria (a Phase 2 inference, not something the manual specifies) have no defined respondent pool at all. Per an explicit decision this phase, KaGADlingan's criteria get live collection too, using the same manually-curated-respondent mechanism as Ethics' teacher/AUH side — this is Claude's design invention, not sourced from the manual, exactly like the criterion labels Phase 2 already had to invent for the same reason.
2. **`Student` and `User` are different Eloquent models with different tables**, discovered while designing the data model. A student physically cannot be inserted as `praise_criterion_scores.rater_id`, which is a foreign key to `users`. Rather than build a parallel response-and-aggregate subsystem, this spec extends `praise_criterion_scores` with a second, mutually-exclusive rater reference (`rater_student_id`), so a student's survey submission becomes an ordinary row in the same table Phase 1/2 already built every scoring computation against — every existing method (`weightedTotal`, `distinctRatersWhoScoredAllCriteria`, `manualEntryCriteriaComplete`, `weightedSourceAverage`) keeps working unmodified.

## 2. Goals

- Replace manual entry for Teaching Effectiveness (student survey, ≥10% roster participation) and Ethics and Integrity (student side + teacher/AUH side, 60/40 blend unchanged) with real survey distribution and collection.
- Extend the same mechanism to KaGADlingan's three `manual_entry` criteria, using a manually-curated named-respondent group in place of an undefined mass-survey pool.
- Auto-derive a suggested Teaching Effectiveness roster from existing Faculty Loading / Class Record data, with mandatory human review before the survey opens, given documented gaps in that data (no reassignment audit trail, substitute teachers invisible to Faculty Loading, cross-section subjects needing special handling).
- Protect student respondents: their identity is recorded (for duplicate-prevention and the participation threshold) but never surfaced to nomination reviewers — only the aggregate score and anonymized/pooled comments are shown.
- Keep every schema change additive and keep Phase 1/2's scoring engine untouched.

## 3. Non-goals (deferred)

- No question-authoring UI polish beyond basic label/reorder editing (no drag-and-drop builder, no conditional branching).
- No automated reminder notifications (email/SMS/push) nudging a respondent with a pending survey — HR sees the pending count and follows up manually.
- No changes to any criterion's weight or scoring formula — this phase only changes how a `manual_entry` criterion's score is populated.
- Point-lookup (Level of Education) stays a manual dropdown — it was never survey-sourced, just a one-time attestation the nominee/nominator makes.
- No automated Faculty-Loading-to-teacher reassignment auditing, substitute-teacher attribution, or `section_students` mirror-table modernization — those are pre-existing gaps in other modules, out of scope here; the roster-editing step in this phase is the mitigation, not a fix to the underlying data.

## 4. Data model

### 4.1 `praise_criterion_scores` — extended

| Column | Type | Notes |
|---|---|---|
| `rater_id` | *(existing FK → users)* | **Becomes nullable.** A row has either `rater_id` set (User rater — every existing Phase 1/2 rater, and this phase's staff/AUH survey respondents) or `rater_student_id` set (Student rater — this phase's student survey respondents), never both, enforced in application code (the service layer that creates these rows), not a DB CHECK constraint, consistent with how this codebase already expresses this class of invariant. |
| `rater_student_id` | FK → students, nullable, cascade | New. Lets a student's survey submission become an ordinary row in this table. |
| `item_scores` | json, nullable | New. The raw per-question Likert answers for a survey-collected row, e.g. `{"q1": 4, "q2": 5, "q3": 3, "q4": 4, "q5": 5}`. Purely informational/auditable — every existing scoring method continues to read only `score`, which is the normalized 0–100 average of these values, and never needs to know `item_scores` exists. Null for every non-survey row (committee scoring, point-lookup, etc. — unchanged from Phase 2). |

**New unique constraint:** `praise_scores_student_unique` on `(nomination_id, criterion_id, rater_student_id)`, alongside the existing `praise_scores_unique` on `(nomination_id, criterion_id, rater_id)`. MySQL's unique index treats multiple `NULL`s in a column as distinct rows, so this is safe to add without conflicting with the existing constraint — a User-rater row (`rater_student_id IS NULL`) is invisible to the new constraint, and a Student-rater row (`rater_id IS NULL`) is invisible to the old one.

### 4.2 New table: `praise_survey_questions`

The Likert item bank per criterion. No question-authoring infrastructure exists anywhere in this codebase today (CSM Feedback's questions are hardcoded in its Vue frontend, not database-driven) — this phase introduces the first one, seeded with reasonable default wording (§6) and editable afterward the same way award-type criteria already are.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `criterion_id` | FK → praise_award_criteria, cascade | Which sub-criterion this question belongs to. |
| `label` | string | The Likert statement, e.g. "Explains lessons clearly." |
| `sort_order` | unsignedSmallInteger | Display order. |
| timestamps | | |

### 4.3 New table: `praise_survey_rosters`

The eligible-respondent list per (nomination, criterion) — a stable, HR-reviewed snapshot, not a live-recomputed query. A row here with no matching `praise_criterion_scores` row is "pending"; a row here with a match is "responded."

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `nomination_id` | FK → praise_nominations, cascade | |
| `criterion_id` | FK → praise_award_criteria, cascade | |
| `respondent_type` | enum('student', 'user') | Which of the two nullable FKs below is populated. |
| `student_id` | FK → students, nullable, cascade | Set when `respondent_type = 'student'`. |
| `user_id` | FK → users, nullable, cascade | Set when `respondent_type = 'user'`. |
| `rater_source` | string, nullable | Only meaningful for Ethics: `'student'` or `'teacher_auh'`, tagging which side of the 60/40 blend this respondent belongs to — mirrors `praise_criterion_scores.rater_source` from Phase 2 so the eventual score row's tag is just copied from here. |
| `added_by` | FK → users, nullable, nullOnDelete | Who added this respondent to the roster. |
| timestamps | | |

**Unique constraint:** `(nomination_id, criterion_id, student_id)` and a separate one for `(nomination_id, criterion_id, user_id)` — prevents adding the same respondent twice to the same criterion's roster (same nullable-column reasoning as §4.1).

### 4.4 `praise_award_criteria.sub_criteria` — one new key

Phase 2 established this JSON column carries `parent_label`/`scoring_method`/`entry_mode` for leaf criteria. This phase adds `participation_rule` for `manual_entry` criteria that get live collection:

- Teaching Effectiveness: `{"participation_rule": {"type": "percentage", "value": 10}}` — complete once distinct student respondents ≥ 10% of that criterion's roster size, rounded up.
- Ethics and Integrity: no `participation_rule` needed — completeness is unchanged from Phase 2 (both `student` and `teacher_auh` sources need ≥1 response each).
- KaGADlingan's 3 criteria: `{"participation_rule": {"type": "all_respondents"}}` — complete once every respondent on that criterion's roster has responded, since it's a small, deliberately-curated group rather than a mass survey.

Criteria with no `participation_rule` key and `entry_mode = 'manual_entry'` keep Phase 2's existing "at least one response" behavior unchanged (nothing regresses for criteria this phase doesn't touch).

## 5. Roster / respondent workflows

### 5.1 Teaching Effectiveness — auto-derive, then HR reviews and edits

From the nomination's page, HR opens the survey for this criterion. The system computes a suggested roster:

1. `LoadAssignment::where('user_id', $nominee->id)->where('school_year_id', $sy->id)->where('assignment_type', 'teaching')->whereNotNull('subject_id')->get()` — every teaching assignment the nominee holds for the nomination's school year (a `period` string on the nomination maps to a `SchoolYear` — see §8 for how this mapping is resolved).
2. For each assignment with a `section_id`: `StudentEnrollment::active()->forSchoolYear($sy->id)->forSection($assignment->section_id)->pluck('student_id')`.
3. For each assignment with `section_id = null` (cross-section subjects — electives, science-core): resolve the grade level(s) the same way `ClassRecordRosterService` already does (subject type + subject's grade level + section-name prefix convention) and query `StudentEnrollment::active()->forSchoolYear($sy->id)->forGrade($gradeLevel)` instead.
4. Union and deduplicate student IDs across every assignment.

This suggested list is presented to HR as editable checkboxes/rows (add/remove individual students) before the survey opens — mitigating the known gaps: a class covered mid-year by a substitute (invisible to `LoadAssignment`), a mid-year subject/section reassignment (no audit trail), or a cross-section computation the reviewer disagrees with. Confirming creates one `praise_survey_rosters` row per selected student (`respondent_type = 'student'`).

### 5.2 Ethics (student side), Ethics (teacher/AUH side), and KaGADlingan's 3 criteria — manually curated

No auto-derivation is attempted for these — the manual either defines a small fixed pool (Ethics' "immediate supervisor-AUH plus 2 colleagues in the same academic unit") or defines no pool at all (KaGADlingan). In both cases HR searches and adds specific respondents through the same UI: search `User::employees()` by name/email, add to the roster with the appropriate `rater_source` tag where relevant (Ethics only). Ethics' student side reuses the exact same auto-derive-then-edit flow as §5.1 (same nominee, same school year, same roster-building logic) since it targets the same "the nominee's students" population Teaching Effectiveness does — Phase 2's spec already established both criteria draw from the same student population, just at different weights.

Once a survey is opened for a criterion, its roster is a fixed snapshot — reopening/editing the roster is a distinct, explicit action, not something that happens automatically if the underlying Faculty Loading data changes later.

## 6. Survey content

No official Rating Form item text is available in this session (the manual references an external "RATING FORM" process without reproducing its item wording here), so this phase seeds a 5-item Likert battery (1–5, "strongly disagree" to "strongly agree") per survey-collected criterion, editable afterward via a small admin screen mirroring the existing award-criteria edit pattern:

- **Teaching Effectiveness** (student respondents): explains lessons clearly; is well-prepared for class; is approachable for questions; gives fair assessments; manages class time well.
- **Ethics and Integrity — student side**: treats all students fairly; is honest and transparent; respects student rights and dignity; models ethical behavior; handles conflicts of interest appropriately.
- **Ethics and Integrity — teacher/AUH side**: demonstrates integrity in professional dealings; is honest and transparent with colleagues; respects colleagues' rights and dignity; models ethical behavior professionally; handles conflicts of interest appropriately.
- **KaGADlingan — Relevance to GAD Mandate**: activities align with the GAD mandate; addresses a genuine gender/development need; is grounded in accurate gender analysis; involves appropriate stakeholders; is documented and traceable to a GAD plan.
- **KaGADlingan — Level of Participation and Collaboration**: engages diverse participants; fosters genuine collaboration across offices/units; is inclusive of marginalized groups; sustains stakeholder engagement over time; is responsive to participant feedback.
- **KaGADlingan — Sustainability and Institutionalization**: is likely to continue beyond the current cycle; has institutional/policy backing; has identified resources for continuation; has been integrated into regular office operations; has a plan for continued monitoring.

**Score normalization:** a respondent's average Likert score (1–5) maps to 0–100 via `(avg - 1) / 4 * 100` (1↔0, 5↔100) — the same "percentage of a defined max" pattern Phase 2 already established for point-lookup and rank-normalized scoring.

## 7. Respondent-facing UI

**Students:** a new "PRAISE Surveys" section in the existing Student Portal (session-based, Firebase/Google-authenticated, restricted to `@crc.pshs.edu.ph`, keyed by `pisaysystemID` — the same identity `praise_survey_rosters.student_id` and `praise_criterion_scores.rater_student_id` point at via `students.id`). Lists pending surveys — roster rows for this student with no matching score yet — each opening the Likert form plus an optional comment field, one submission per criterion.

**Staff respondents** (Ethics' teacher/AUH side; KaGADlingan's named respondents): a new "My PRAISE Surveys" page under the existing Rewards module. Being named on a roster *is* the authorization to respond — no separate permission needed, matching how a named committee seat already authorizes scoring today. Same Likert form pattern as the student side.

Both submission paths do the same thing server-side: validate the item answers, compute the normalized score via §6's formula, write one `praise_criterion_scores` row (student variant sets `rater_student_id`; staff variant sets `rater_id`, both leave the other null), and re-run the extended `manualEntryCriteriaComplete()` (§4.4/§8) to see whether the nomination can advance.

## 8. Workflow and scoring integration

- **Period → SchoolYear resolution:** `PraiseNomination.period` is a free-text string today (e.g. "CY 2026"). Resolving it to a `FacultyLoading\SchoolYear` row for the roster query in §5.1 needs a lookup — this phase adds a small `SchoolYear::where('name', 'LIKE', ...)` best-effort match with a manual override (HR picks the correct school year from a dropdown if the automatic match is wrong or absent), rather than requiring `period` to be reformatted retroactively across Phase 1/2 data.
- **`PraiseScoringService::manualEntryCriteriaComplete()`** is extended: for each `manual_entry` criterion, read `sub_criteria.participation_rule` (§4.4). No rule → Phase 2's existing "at least one response" behavior (unchanged, so Phase 2 award types and any future ones default safely). `type: percentage` → count distinct responses (both `rater_id` and `rater_student_id` count) versus that criterion's `praise_survey_rosters` row count, rounded up. `type: all_respondents` → every roster row for that criterion has a matching score.
- **`PraiseWorkflowService`** gains a small new surface for opening/editing a survey roster and recording a submission — these are additive methods alongside `submit()`/`screen()`/`recordEvaluation()`, not changes to them.
- **Privacy enforcement point:** the nomination Show page, evaluation panel, and PDF query criterion scores for display exactly as Phase 1/2 already do (`criterionAverages()`, `weightedTotal()`) — these remain aggregate-only by construction. The one place that must actively *avoid* exposing student identity is any UI that lists individual `praise_criterion_scores` rows with rater names (today's evaluation panel does this for committee scoring) — this phase's rendering of survey-collected criteria never lists individual rows, only the aggregate and a pooled, unattributed comment list.

## 9. Testing approach

TDD per project convention, extending Phase 1/2's test files and patterns: schema tests for the new columns/tables; model tests for the new nullable-rater invariant and the two roster relations; scoring-service unit tests for the three `participation_rule` branches; feature tests for roster auto-derivation (including the cross-section and multi-assignment union cases), roster editing, student survey submission (via a faked Student Portal session), staff survey submission, and the privacy boundary (asserting a nomination's Inertia props never include a named student's individual score/comment for a survey-collected criterion).
