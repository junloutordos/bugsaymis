# PMS equipment sheet: not attended, removal, scrolling, redesign

Approved by the user in chat on 2026-12-23 (option A). Colour: Atlas blue (`indigo-*` classes are repainted to it).

## Why
Equipment gets transferred or damaged after a schedule is set. Staff need to say so on the sheet, or take the
item off, without losing what was already signed or done. The wide sheet must scroll left to right.

## Goals
- Frozen No. and Description columns, always-reachable horizontal scroll, cards on phones.
- Mark a scheduled cell Done or Not attended (with a reason), singly or in bulk; undo.
- Remove from schedule with a reason; restore; history kept.
- Optional (ticked, never automatic): set equipment For Repair / For Disposal / Disposed, or move it to another room.
- Flag equipment whose room differs from the schedule's room.
- Official form PSHS-00-F-GSM-06 layout stays; adds red x and a remarks list.

## Non-goals
Re-approval by OCD after a removal. Changes to the schedule list page. Version bump or deploy.

## Fixes included
Agent Check history no longer counts as done; marks are tied to the scheduled date, not the actual date;
a date is "done" only when every active item is marked; editing a schedule keeps unchanged dates;
view-only users get no action controls.

## Approaches
A (chosen): add columns to `ict_pms_equipment` and `ict_pms_history`. B: new per-date table, needs conversion.
C: detach the pivot row, loses the trace on a signed form.
