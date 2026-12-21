# IPCR V2 Journey Bar — design

Date: 2026-12-21 · Status: awaiting approval · Scope: IPCR V2 only (all six role pages)

## Intent

People who file, review, rate or sign an IPCR cannot tell where the document is in the process, whose turn it is, or what to do next. Today there is a small status pill next to the title and an audit timeline at the very bottom. The owner wants every role to see, on every IPCR page, a premium, comprehensive "journey" that answers three questions at a glance: **where are we, whose turn is it, what happens next**, plus a built-in guide for how to use the page.

## Decisions made with the owner

- **Audience:** all roles, one shared bar on every IPCR V2 page (Employee, My Unit, Division Chief, HR, PMT, Admin).
- **Layout A (chosen from mockups):** a full "journey" card above the document: stepper, a highlighted "your turn / waiting" box with what is still missing, and a collapsible guide. The stepper collapses to a slim pinned bar once scrolled past, keeping "where we are" visible. (The pinned slim bar is the assistant's addition from Layout B, flagged for approval.)
- **Colours:** the app's existing `indigo-*` classes, which are already the Atlas blue scale (`#0068D6` action, `#093F87` text, `#D9EEFF`/`#EFF8FF` tints). No new colours, no gradients or glass effects (house style).

## Goals

1. One component, `IpcrV2JourneyBar`, rendered on all six pages, driven by `ipcr.status` plus the viewer's role.
2. Six stages with a clear current marker and completed/pending states.
3. A role-aware status line: "Your turn: …" or "Waiting on …", naming the person or group where known.
4. A "what's needed" checklist for the owner's own steps (e.g. accomplishments filled, evidence attached), computed from data the page already has.
5. Returned states shown prominently with the reviewer's reason (from the latest status log remark).
6. A collapsible "How this page works" guide, text per role and stage.
7. Works at 390px phone width; accessible (labelled stepper, not colour-only).

## Non-goals / anti-goals

- No change to the workflow, permissions, transitions, ratings or any stored data. Display only.
- Not touching IPCR V1, the print PDF, or Monitoring pages.
- No new backend endpoints unless a page lacks a prop the bar needs (see Open items).
- Must not make the document harder to reach: the bar must fold down so the table stays near the top.
- Must not claim a person's turn when the data does not say so ("Waiting on the supervisor" is only shown when the chain lookup supplies one).

## The six stages (mapped from the 11 statuses)

| # | Stage | Statuses | Who acts |
|---|---|---|---|
| 1 | Set targets | New Target, Returned for Revision | Employee |
| 2 | Supervisor review | For Review | Supervisor / Division Chief |
| 3 | Do the work | Targets Approved | Employee (accomplishments, evidence) |
| 4 | Rating | Submitted for Rating, Rated & For PMT Review | Supervisor / Division Chief |
| 5 | HR / PMT review | Submitted to HR, Submitted to PMT, PMT Returned for Revision | HR, PMT |
| 6 | Director signs | Approved by PMT, Director Signed | PMT / Director |

The status-to-stage and status-to-owner mapping lives in one pure JS module (`ipcrJourney.js`) so it is unit-testable and the single source of truth. "Submitted to HR" is optional in the workflow, so stage 5 is "done" only at PMT approval.

## Per-role "next step" wording (examples; final copy in the plan)

- **Employee:** "Your turn: finalise targets, then Submit for Review." · "Waiting on your supervisor to review your targets." · "Your turn: fill in your actual accomplishments and attach evidence, then Submit for Rating."
- **Supervisor / Division Chief:** "Your turn: review {name}'s targets. Approve, or return with a reason." · "Your turn: rate {name}'s accomplishments, then Submit to PMT."
- **HR / PMT:** "Your turn: check and approve, or return for revision." · "Approved. Waiting for the Director's signature."
- **Everyone, at the end:** "Signed on {date}. This IPCR is final. Print the PDF."
- **Returned:** a red "Returned for revision" state in the bar with the reason and who returned it.
- **Closed period / read-only viewers:** "Read-only: the rating period is closed" / "You are viewing {name}'s IPCR".

## Approaches considered

1. **Banner on top, folding to a pinned slim bar (chosen).** Most room for instructions and the checklist; the document is never hidden because the card folds. Costs about 190px of height when expanded.
2. **Slim sticky bar + side drawer.** Smallest footprint, but the guidance is one click away, which defeats the goal of telling people what to do without asking.
3. **Left progress rail.** Reads like a checklist, but takes about 190px of width from an already wide table and has to relocate on phones.

## Constraints

- Vue 3 `<script setup>`, plain JS, Tailwind, Heroicons outline; Inertia pages. No TypeScript.
- Reuse existing building blocks (`AppCard`, status helpers). The existing status pill colours in `ipcrStatusClass.js` include violet/purple; leave them unless the owner asks, since they are shared with V1.
- The pin-confirm flow on submit buttons stays as is; the bar's primary button must call the same handlers, not a copy.
- Verify at 390px and desktop. `vite build` has not been run in this environment before; the plan must include running it or the compiler check.

## Parts left to the builder

- Exact copy for every role and stage (draft from the table above, reviewed by the owner).
- Folding behaviour details: the guide's open state remembered per user in localStorage; the pinned slim bar trigger (IntersectionObserver on the card).
- Checklist rules: "accomplishment filled" counts rows with `actual_accomplishment` empty among items needing one; "evidence attached" uses the `evidence` prop the Employee page already receives.
- Where the primary action button lives: the existing bottom action bars stay; the journey card repeats the primary action for convenience.

## Open items to verify while building (assistant's calls, marked)

- **Who acts after "PMT Returned for Revision"** (the status moves only to Targets Approved). Call: show it in stage 5 as "Returned by PMT" and describe the owner as the supervisor, but confirm against the Division Chief controller before writing the copy.
- **Supervisor name** is already passed to all show pages (`supervisor`); the Admin and HR pages may lack the evidence prop, so the checklist is hidden there.
- **Returned reason:** read from the latest `status_logs` entry with `remarks`; Employee and DC pages load `statusLogs.actor`, the others must be checked.

## Testing

- Unit tests for `ipcrJourney.js` (every one of the 11 statuses × role resolves to a stage, owner and next-step string; unknown status falls back safely).
- Backend: assert each role's show controller returns the props the bar needs (`supervisor`, `status_logs`).
- Compiler check of every touched `.vue` file, then `vite build` if it can run; browser click-test at 390px and desktop after deploy (owed, as for all UI work).
