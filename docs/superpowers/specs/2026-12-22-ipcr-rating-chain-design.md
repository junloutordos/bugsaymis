# IPCR V2 rating chain — design

Status: chain and phases approved 2026-12-22; this document awaits review.

## Intent
Each IPCR row is rated by the person who knows that work, following a rating chain that HR can see and change. Nobody rates themselves, and no row is silently left unrated.

## Goals
- Configurable "who rates whom", shown as a map, checkable for any person.
- Every row shows its rater and why.
- A rater sees only their own rows and evidence.
- Ratings are complete, attributable and auditable.

## Non-goals
- No rating panels or averaging several raters.
- No change to division weights or rubric percentages, except how not-applicable items are skipped (see Not applicable).
- No IPCR for the Campus Director: the Director is covered by the OPCR.
- IPCR V1 is untouched. IPCRs already past rating are not changed.

## Approaches
- A. Completeness check only: quick, raters still guess.
- **B. A rater for each row, from configurable rules (chosen).**
- C. Panel per row, averaged: heavy to run and explain.

## Roles on one IPCR
- **Primary supervisor** (today's `immediateSupervisorFor`): approves targets, writes comments, can send back. Rates the rows that resolve to them.
- **Row rater:** scores their rows only. Their score is final; the primary supervisor can send it back with a comment but not overwrite it.
- **Division Chief:** submits to PMT once every row is rated or confirmed not applicable.

## Rating chain (seeded defaults, all editable)

| Row or ratee | Rater |
|---|---|
| Faculty teaching load | The faculty member's Academic Unit Head |
| Academic Unit Head's teaching load and headship | Asst. CID Chief, Academic Affairs (ACIDAA) |
| Research advisory (G10–G12) | Academic Unit Head, Research |
| ALP club advisers | ALP Coordinator |
| Homeroom and HR/Academic advisers | Homeroom Coordinator for the grade band |
| SCALE advisers | SCALE Coordinator |
| LeAP advisers | LeAP Coordinator |
| ALP, Homeroom, SCALE, LeAP, GPTA, Alumni Coordinators; SG Adviser | Asst. CID Chief, Student Affairs (ACIDSA) |
| LMS, Science Immersion (AYP, SYP), Technology Licensing | ACIDAA |
| ACIDAA and ACIDSA, including any teaching load | CID Chief |
| Student Conduct Officers, DRRM and External Affairs Coordinators | Campus Director |
| Committee members | Committee chair |
| Committee chairs; special assignments | Campus Director, or an assigned rater |
| Asst. SSD Chief; Asst. FAD Chief | SSD Chief; FAD Chief |
| CID, SSD and FAD Chiefs, including any teaching load | Campus Director |
| Non-teaching staff and anything without a rule | Primary supervisor |

## Resolution
Most specific wins: reassignment on this row → work plan rule → designation rule (or committee seat) → designation category rule → primary supervisor → Campus Director.

One exception, for teaching and research rows: where the chain names a rater for the ratee's own position (Division Chiefs, Assistant CID Chiefs, Unit Heads), that wins over a work plan rule, because one teaching plan is shared by every teacher. A work plan rule naming a specific person still wins.

- Rater types: primary supervisor; holder of a designation; holder of a role; the ratee's Academic Unit Head; the committee's chair; Campus Director; a named person.
- **Never self.** If the resolved rater is the ratee, or the position is vacant or inactive, move to the rule of the rater position's own rater, ending at the Campus Director.
- Holders are read from the rating period's academic term. More than one holder: the chain map flags it and the rule must name one.
- Raters are resolved live until the employee submits for rating, then **stored on the row**. Later rule changes do not move it.
- Work plan `rated_by` free text is replaced by a structured rule. Existing text is offered as a suggested mapping on a review screen; nothing is mapped silently.

## Data (additive migrations only)
- `ipcr_rater_rules`: what it applies to (work plan, designation, designation category, committee chair, committee member, source type), rater type, rater reference, active flag.
- Work plans: which of Quality, Efficiency and Timeliness apply (default all).
- Core and support item tables: the columns marked N/A, and by whom.
- Core and support item tables, nullable: `rater_id`, `rater_reason`, `rated_by_id`, `rated_at`, `na_requested_by`, `na_reason`, `na_confirmed_by`, `na_confirmed_at`.
- Settings: require all rows rated (default on), allow not applicable (default on), reminder interval in days.
- Permission `ipcr.v2.rating-chain.manage`, granted to HR and Administrator.
- A row's source comes from its employee function: load assignment (designation, teaching, research), committee assignment, or a personnel-assigned plan.

## Rating flow
1. Employee submits for rating. Raters are stored; each rater gets one notice, not one per row. The employee's accomplishments, links and self-ratings lock.
2. Raters score in the rating workspace. They can mark a row not applicable with a reason, which the Division Chief confirms.
3. The student evaluation score stays automatic; that row's rater scores Efficiency and Timeliness.
4. The primary supervisor can send the IPCR back to Targets Approved with a reason. Scores are kept; rows the employee then changes must be rated again.
5. When all rows are resolved, the Division Chief is notified and can submit to PMT. Submit is refused while any row is open.
6. The primary supervisor or an Administrator can reassign an unrated row, with a reason. The new rater cannot be the ratee.

## Not applicable (N/A)
N/A is skipped, never counted as zero. It works at three levels.

| Level | Who sets it | Effect |
|---|---|---|
| One column (Q, E, T, or a teaching-rubric criterion) | The work plan, ahead of time; or the row rater, ticking it | The row averages only the other columns. Rubric percentages are shared out in proportion. |
| Whole row | The row rater, with a reason; Division Chief confirms | The row is left out and the other weights in that part adjust. |
| Whole part (Core or Support with nothing left, or none assigned) | Follows from the rows | Its weight is shared across the other parts in proportion. |

- A work plan has a tick per column, "applies to this target", all on by default. Columns it turns off show N/A to the employee and the rater, and the rater can't score them. Only those who manage the rating chain can change the ticks.
- A rater's column tick needs no confirmation. It is shown on the row and in the history with who ticked it.
- At least one column must be scored. If none apply, use whole-row N/A.
- Self-ratings follow the same columns, so an N/A column never blocks the employee's submission.
- A student evaluation that isn't available yet is **pending**, not N/A, unless the plan turns Quality off.
- The record, summary table, printed PDF and committee rating screen all show "N/A" and average only what applies.
- If every part is N/A there is no final rating, and the IPCR can't be signed.
- A missing OPCR rating is missing data, not N/A: signing is refused until it is entered.

The existing committee chair rating screen keeps working for committee rows and writes the same fields.

## Screens
White cards, navy text, one blue for actions, no gradients; usable at 390px and in night mode.

1. **Rating chain map** (HR, Administrator): the chain as a tree with holders; a detail panel (rates whom, vacant fallback); health check (vacancies, two holders, self-rating, loops, plans with no rule); "Check a person" lists each row, its rater and why.
2. **Rating workspace** (any rater): progress, group by target or person, 1–5 by click or keyboard, evidence alongside, autosave, not applicable, Submit.
3. **Who rates this IPCR** (on the record): rater, reason and status per row; remind; reassign.
4. **Progress view** (HR, Division Chiefs): rows rated by division and by waiting rater.

## Phases
1. **Chain map.** Rules, seeds, resolver, map, health check, person check, `rated_by` mapping. Changes no ratings.
   The per-column ticks on work plans can be filled in here, ahead of their use in phase 2.
2. **Row raters.** Stored raters, workspace, access limits, completeness gate, column, row and part N/A, locking, notices. IPCRs submitted for rating before this release keep the old formula.
3. **Follow-through.** Reassign, reminders, send back, progress view.

Each phase is released and verified on its own; the chain is checked by HR before phase 2 is switched on.

## Also in scope
- A holder of the Campus Director (OCD) role cannot generate an IPCR. Existing records stay.

## Testing
Resolver: each row of the chain table, self and vacancy fallback, term boundaries. Access: a rater cannot read or write other rows. Gate: submit refused with open rows. N/A: each level, rubric reweighting, a part with nothing left, all parts N/A, and that N/A never counts as zero. Migration and seed safe to run twice.

## Left to the builder
Exact table indexes, component breakdown, copy, and reminder scheduling.

## Before release
Check designations and holders in production (this design was read from the development database) and have HR confirm the chain against the campus PMS guidelines.
