# Request Center public pages and Now serving: polish

Approved in conversation 2026-12-15. Mockups in `../mockups/swr-0039-public/`.

## Why
The public form is one long page, offers current students, marks no required field and lists errors away from their fields. It is still closed to the public.

## Decisions
- Public page is for **alumni or former students** (and their representatives). Students file through the student portal; parents of current students have no public route. The server accepts series A only from the public page and offers only alumni documents.
- Four steps on one page: About you, Documents, Requirements, Review and verify.
- Required (red *): who is filing, scholar's name, year graduated or last attended, email, **contact number**, consent, at least one document, purpose, page counts, required attachments, email code. Representatives also: own name, ID, authorization letter.
- Errors: under each field, summary at the top, focus the first; server errors open the step that owns them. 12 MB total checked in the browser. Say when no new code could be sent.
- Typed answers survive a refresh (sessionStorage, cleared on submit). Files are not stored.
- Tracking, Find my requests and survey share the look.
- Now serving: large Now calling, next per line, QR with three steps, full screen, wake lock, spoken number with an on/off button, closed and reconnecting states. Fits 16:9 without scrolling.

- Names are entered as last, first, middle (optional) and extension (optional), for the record owner and for a representative. They are joined into the existing full-name field ("First Middle Last Ext"), so no database or staff-screen change.
- Now serving top bar uses Atlas blue (#0088F0).

## Approaches
Steps on one page (chosen) over a long page with a progress sidebar (still feels long) and saved server drafts (stores personal data before submission).

## Not doing
Student portal form, staff screens, online payment, drafts on the server.
