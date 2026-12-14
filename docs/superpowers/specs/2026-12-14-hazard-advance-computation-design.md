# Hazard Pay — Advance Computation

Date: 2026-12-14. Status: awaiting approval.

## Intent
The Hazard Committee chair needs December computed before the month ends (year end).
Approved leaves that have not happened yet, or whose DTR is not yet generated, must appear.
In January DTR is regenerated for December and the actual figures are computed.

## Cause today
`HazardReportService` reads DTR records only, and `DTRService::generate()` skips future dates.
A day with no record is absent from Working Days, Days not in Campus and Remarks.

## Decided by the owner
- Remaining unfiled working days count as present.
- Actual days are computed in January after DTR regeneration.
- Holidays come from the HR holiday calendar (dev copy has Dec 8, 24, 25, 30, 31).

## Approaches
- A: list approved leaves only. Rejected: rates would rest on part of the month.
- **B (chosen):** actual DTR to a cut-off, projection after it.

## Goals / non-goals
Goals: a complete advance report for the month; January actual without losing the advance;
a visible difference between the two.
Non-goals: peso amounts, writing to DTR records, automatic payroll adjustment.

## Day rules (advance basis)
In order, first match wins:

| Day | Result |
|---|---|
| Holiday (HR calendar, by employee category) or non-working day per official time (Mon–Fri if none) | Not a working day |
| Approved leave | Leave, 0 |
| Full study leave, travel marked on DTR, or OCD-approved travel request | Not in campus, 0 |
| On or before cut-off, with DTR record | Actual, today's rules |
| On or before cut-off, no DTR record | 0, listed as a warning |
| After cut-off | Projected, 1 |

Cut-off defaults to yesterday and must fall inside the period.
Gate passes and WFH after the cut-off are not known and are ignored.

## Actual basis (the report as it is now)
One change: an approved leave shows on a working day that has no DTR record.

## Advance and actual side by side
- `hazard_period_reviews` gets `basis` (`actual` default, or `advance`) and `cut_off_date` (nullable).
  The unique key on the period becomes period + basis. Migration is compatible with the running code.
- Each basis has its own employee statements, committee sign-offs, snapshot and endorsement.
  The endorsed advance stays unchanged when January's actual is computed.
- In the actual report of a period that has an endorsed advance: a list and column of employees whose
  exposure days or rate differ. Accounting applies any adjustment outside the module.

## Screens and outputs
- Report: Advance / Actual switch and cut-off date; Actual and Projected days shown separately;
  day strip marks projected days.
- PDF titled "Advance Computation" with the cut-off date; Excel carries the same columns.
- Remarks: approved leaves by type and date; a note that days after the cut-off are projected.
- Statements and `/my-hazard` say the figures are an advance computation.
- Overview warnings: pending (unapproved) leaves in the period, past days with no DTR,
  leaves approved or cancelled after submission.

## Constraints
TDD on the scratch test database; new screens checked at 390px; audit actions get PHRASES entries;
deploy only when told.

## Left to the builder
Layout details, warning wording, how the projection is structured in the service.

## Open, not blocking
Whether accounting needs written approval to pay on a projection (rule not checked).
