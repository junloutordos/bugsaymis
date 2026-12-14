# Request Center (SWR-2026-0039) - design

Approved 2026-12-14. Phase 0 mockups: `../mockups/swr-0039/`.

## Intent
Students, alumni (or representatives) and personnel request school records, track them, and claim them.
The office meets and can show ARTA processing times.

## Approaches
1. **One Request Center, three numbering series (chosen).** One workflow to build and report on.
2. Two separate tables and screens, as the request's plan had it. Duplicates the workflow.
3. Extend Document Tracking. It is not built around public requesters.

## Decisions
- Numbers: `A-YYYY-MM-XXX` alumni, `S-YYYY-MM-XXX` current students, `I-YYYY-MM-XXX` internal. Sequence never resets; next number is settable.
- No passwords for alumni or representatives: email code, private tracking link.
- Document catalogue is editable (audience, fee, processing days, ARTA class, requirements). Defaults follow the Citizen's Charter. Days cannot exceed the ARTA limit (3/7/20).
- Workflow per document is editable, sequential only, ends in Release. Default: review, order of payment, payment, prepare, release. Payment steps skipped when free.
- A request keeps the fee, days and steps it was filed with. Setting changes are logged.
- Statuses: Submitted, Received, Under Processing, Ready for Release, Released, Returned, Disapproved, Cancelled.
- ARTA clock: working days less holidays; starts at Received, pauses while Returned or unpaid.
- Queueing: due-date work list, walk-in tickets, counter screen, Now Serving display.
- CSM: reuse the existing survey, no-login link for outside requesters, never blocks release.
- Uploads as base64 to private S3. Migrations additive.

- **Release is manual** (decided 2026-12-14): no digital delivery, no upload of the finished document. Release records claimant, ID shown, releasing officer and time.
- **Digital release is reserved for future use:** `release_mode` and attachment `kind` exist in the schema, only manual is accepted now.

## Phases
1. Catalogue, workflow editor, forms, numbering, tracking, release, printable slip, emails.
2. Order of payment, receipts, walk-in queueing.
3. ARTA dashboard and CSM.

## Open
Last A and S numbers used; certification fee (charter none, form P20/page); internal document list;
privacy notice and retention period (privacy officer) before launch.
