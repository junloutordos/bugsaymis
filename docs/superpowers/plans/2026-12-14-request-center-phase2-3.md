# Request Center Phase 2 and 3 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:executing-plans, task by task.

**Goal:** Order of payment and walk-in queueing (Phase 2), then the ARTA dashboard and CSM feedback (Phase 3).

**Architecture:** Extends the Phase 1 Request Center. Queue tickets are their own tables and may point to a request. Screens poll; no websockets. CSM reuses `csm_responses` and the existing CSM dashboard.

**Spec:** `docs/superpowers/specs/2026-12-14-request-center-design.md`; mockups `docs/superpowers/mockups/swr-0039/` (3, 4, 6).

## Global Constraints

- Same branch and worktree as Phase 1 (`feat/request-center`), after its review fixes. No merge, push or deploy without the owner's word.
- Additive migrations only. Plain JS. PH locale, Asia/Manila days. New screens checked at 390px and desktop.
- The system never prints an official receipt. It records the number the cashier issued.
- The public display shows ticket numbers and window names only, never a name or request number.
- The survey never blocks release or any status change.

## Review Focus

1. Two staff press "Call next" together: each gets a different ticket.
2. A new day: ticket numbers restart at 001 and yesterday's waiting tickets do not reappear.
3. A request whose fee changes after its order of payment was issued: the printed order keeps the old amount.
4. Dashboard month with no releases: shows "No releases yet", not 0% or a division error.
5. A survey link opened twice, or for a request not yet released: one answer only, and only after release.

---

## Phase 2

### Task 1: Order of payment
**Files:** migration (`rc_payment_orders`: number, request_id unique, amount, lines json, issued_by, issued_at); `PaymentOrder` model; `RequestNumber` series `OP`; `PaymentOrderPdf` and view; routes on queue, tracking, portal and My requests.
**Produces:** completing an `order_of_payment` step creates one `OP-YYYY-MM-XXX` with the amounts at that moment.
**Tests:** one order per request with paid items only; amount unchanged after a catalogue fee edit; free requests get none; PDF starts `%PDF`; only the request holder can open it.

### Task 2: Collections list
**Files:** `CollectionsController`, `Pages/RequestCenter/Collections.vue`, Excel export (PhpSpreadsheet).
**Produces:** by date range: OP number, request number, payer, amount, OR number, OR date, cashier; total.
**Tests:** only `request-center.process` holders with Cashier or Accountant role, or managers; total matches rows.

### Task 3: Queue windows and tickets
**Files:** migration (`rc_windows`: name, prefix, role_name, is_active; `rc_tickets`: window_id, day, seq, priority, status waiting|serving|done|no_show, request_id nullable, called_window, called_at, done_at, served_by); `QueueDesk` service; window settings on Request Settings. Seeded: R "Window 1" (Registrar), C "Cashier".
**Produces:** `issue(Window, bool $priority, ?RecordRequest): Ticket`, `callNext(Window, User): ?Ticket`, `recall`, `finish`, `noShow`, `transfer(Ticket, Window)`.
**Rules:** numbers per window per day; priority tickets (senior, PWD, pregnant) are called first; one "serving" ticket per window; row lock on issue and call.
**Tests:** numbering, daily restart, priority order, no double call, transfer keeps the priority flag, only the window's role may operate it.

### Task 4: Counter screen
**Files:** `CounterController`, `Pages/RequestCenter/Counter.vue`, printable ticket (small PDF).
**Produces:** pick a window; issue ticket (optionally priority, optionally linked to a request by number); Call next, Recall, Done, No show, Send to Cashier; waiting list; open the linked request.
**Tests:** each action over HTTP, permission refusals.

### Task 5: Now Serving display
**Files:** `DisplayController`, `Pages/RequestCenter/Display.vue`, setting `display_key` (shown and regenerable in Request Settings).
**Produces:** `/requests/display/{key}`, full screen as mockup 6, polls every 5 seconds, plays a chime on a new call after one tap to allow sound.
**Tests:** wrong key 404; payload holds only ticket codes and window names.

## Phase 3

### Task 6: CSM on released requests
**Files:** `SurveyController`, `Pages/RequestCenter/Survey.vue` reusing `Components/CsmForm.vue` fields; routes for tracking token, portal and My requests; link on the released email and tracking page; `RecordRequest` added to the CSM dashboard labels.
**Produces:** one `CsmResponse` per released request (`respondable` = request, `user_id` null for outsiders), office taken from the workflow's first role.
**Tests:** refused before release; second submit ignored; outsider needs no account; appears under "Record Request" in CSM.

### Task 7: ARTA figures
**Files:** `ArtaReport` service.
**Produces:** `month(Carbon): array` with released on time (%), average working days used (pauses excluded), per-document used against committed, overdue now, due today, six-month on-time/late series, SQD dimension averages and Charter awareness from the survey answers, and a needs-attention list. Migration adds `rc_items.paused_days` so used time excludes pauses.
**Tests:** fixed-date scenario with a holiday and a pause; empty month returns nulls.

### Task 8: ARTA dashboard and export
**Files:** `DashboardController`, `Pages/RequestCenter/Dashboard.vue` (mockup 4), Excel export; permission `request-center.reports` for Registrar and OCD (Administrator passes anyway).
**Tests:** permission; export opens and holds the month's rows.

### Task 9: Whole-module check
RequestCenter, StudentPortal and CSM tests, `npm run check:theme`, `npx vite build`, screenshots, one fresh reviewer over both phases.
