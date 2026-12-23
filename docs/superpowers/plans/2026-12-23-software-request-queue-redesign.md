# Software Request Queue Redesign Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans.

**Goal:** A queue page that fits a laptop screen, with count cards, clear status badges, view/delete actions, and a recoverable delete.

**Spec:** approved in conversation, 2026-12-23.

## Global Constraints
- Server-side sort, filter, pagination, export and print keep working, including all nine sorts.
- Indigo-dominant; colour only for status and urgency; no gradients. Desktop, 390 px, day and night.
- Additive migration only. No push, merge or deploy.

## Review Focus
1. Deleting the newest request must not let its number be reused.
2. A deleted request is hidden from the queue, counts, requester list and agent API.
3. In development / released requests cannot be deleted, even by a direct request.
4. Deleting the only row on page 2+ returns to the previous page.

## Tasks
- [x] 1. `deleted_at` migration, `SoftDeletes` on `SoftwareRequest`, `generateNo()` counts trashed, `SoftwareRequestService::delete()`, `DELETE software-requests/manage/{id}`, audit phrase, `deletable` on queue rows. Test: `tests/Feature/SoftwareRequests/DeleteRequestTest.php`.
- [x] 2. `AppFilterBar` shows the search slot on desktop. Test: `tests/js/filterBar.test.mjs`.
- [x] 3. Queue page: count cards, six columns, `QueueStatusBadge`, actions, confirm + toast, "More filters", export menu, phone cards.
- [x] 4. Screenshots with sample data; delete the harness; commit.
