# Gate Pass Returns — Design (2026-12-11)

## Intent
HR needs to see who has not returned an approved gate pass slip (after month end or any date range, by employee
category or everyone), remind them, and stop the DTR covering that date from being printed until it is settled.

## Goals
- An HR report of unreturned gate passes with actions, reminders and PDF/Excel export.
- Employees are told clearly what is missing and what to do.
- DTR printing is held back server-side for the period that contains an unreturned pass.
- Fix: recorded gate pass times on `Approved` passes are not deducted from the DTR today.

## Non-goals
- No new "slip received" step: HR recording the actual time out is the proof of return.
- No blocking of DTR viewing, penned entries, period submission or filing of the printed DTR scan.
- No mobile push beyond the existing bell / web push.

## Anti-goals
- Old passes with no recorded time must not block anyone on day one.
- A batch print must not fail because one employee is held.

## Approaches considered
| Approach | Trade-off |
|---|---|
| **A. Derive from the recorded times (chosen)** | No extra HR step, never stale |
| B. Separate "slip received" tick | Mirrors the paper, but two states can disagree |
| C. Nightly job storing flags | A settled pass could stay blocked until the next run |

## Rules

**Unreturned** — all of:
1. Status `Approved` or `OCD Approved` (a pending cancellation request does not lift it).
2. The pass date is before today and more than *grace* working days have passed (weekends and holidays that
   excuse work for the employee's category do not count). Default grace: 3.
3. Actual time out is blank.
4. HR has not marked it **Not used** or **Waived**.

**Actual time in is optional** (user's decision), because some Official Business and Official Time trips do not
return. When it is blank, the **time in applied for on the pass** counts as the return time:
- The pass is returned (and stamped HR-checked) once the actual time out is recorded.
- DTR deduction, DTR checklist minutes and hazard in-campus hours use actual time out → effective time in.
- The stored actual time in stays blank, so the PDF and screens never show a time HR did not record
  (screens label the fallback "applied").
- If the applied time in is also blank, or is not after the actual time out, the pass is returned and nothing
  is deducted.

**Undertime is filed as a Personal pass** (user's statement). The form has no `Undertime` type, so the existing
rule that adds undertime never fires for new passes. For passes dated 2026-11-25 or later:
- (User confirmed) all time outside on a `Personal` pass (returned or not) counts as DTR undertime.
- (User approved) `Official Business` and `Official Time` are no longer deducted from hours worked or undertime.
  Hazard in-campus hours still remove the time outside, and the pass still appears on the DTR checklist.
- Nothing is counted twice. Hours: only the part of a pass that falls inside the punched presence is deducted.
  Undertime: the part already counted because the employee punched out early is not added again; with no
  departure punch the whole pass counts.

**DTR print block** (user's decision: only the DTR covering the pass date)
- Active only when the block is switched on AND a tracking start date is set. Passes dated before it never block.
- Applies to: HR single print, HR checklist, HR batch print, employee's own checklist.
- Single prints show a "DTR held" screen listing the passes. Batch prints everyone else and lists who was held.
- HR may **release** an employee's DTR with a reason. A release covers only the passes outstanding at that moment;
  they stay unreturned in the report and in reminders.
- No role bypasses the block, Administrator included.

**HR actions** (permission `hr.gatepass.returns.manage`; never on one's own pass): record actual times, Not used,
Waive (reason required), undo either, send reminders, release a DTR, change settings, export.

**Reminders** — one message per employee listing all their unreturned passes (email + bell). Manual: one,
selected, or all filtered, with a preview; at most one per employee per day. Automatic (off by default): daily at
07:15, when the last reminder is at least 3 days old. Month-end summary to HR (off by default): on the 1st.
A blocked print also sends the employee a bell notice, at most once per day.

## Screens
- **Gate Pass → Returns** (`/hr/gatepass/returns`): filters (month, default last month, or date range; category:
  all, Plantilla, COS, or one of the four; division; name), tiles (unreturned passes, employees, over 7 days,
  return rate), one row per employee expandable to passes, bulk reminder, exports, settings drawer.
- **Warning banner** on My DTR and Gate Pass for the employee's own unreturned passes.
- **DTR held** screen.
- Look: existing App* components, indigo-dominant, status colour only for real status, usable at 390px.
  PDF export: neutral, no purple.

## The deduction fix
`Approved` passes dated **2026-11-25 or later** (when the Division Chief's approval became final) are deducted like
`OCD Approved`; cancellation reverses it. A dry-run-by-default command recomputes unlocked DTR days and lists
locked ones. Effects to tell HR: late/undertime/hours change on those days, and hazard in-campus hours for
25 Nov onward change too. Running it in production needs its own go-ahead.

## Defaults chosen by the builder (check these)
- Grace of 3 working days also applies to the print block, so a pass from the last 3 working days of a month does
  not block yet. HR can lower it to 0.
- Optional time in applies to every type, Personal included.
- The applied-time fallback changes DTR figures only for passes dated 2026-11-25 or later, so older DTRs do not move.
- The new permission is granted to Administrator and to roles holding `hr.gatepass.cancel.force`.
- Everything new ships switched off except the report and the deduction fix.
