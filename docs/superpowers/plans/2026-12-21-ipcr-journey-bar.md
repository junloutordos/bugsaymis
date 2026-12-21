# IPCR V2 Journey Bar Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Show every IPCR V2 viewer, on all six role pages, where the document is in its six-stage journey, whose turn it is, what to do next, and a collapsible "how this page works" guide.

**Architecture:** A pure JS module (`ipcrJourney.js`) maps status + viewer role to stage, turn, headline, checklist and actions, and is unit-tested with `node --test`. A guide-copy module supplies the per-stage instructions. One presentational component, `IpcrV2JourneyBar.vue`, renders the result and emits `action` keys; each page maps keys to the handlers it already has. Display only: no backend, workflow, permission or data change.

**Tech Stack:** Vue 3 `<script setup>` (plain JS), Inertia, Tailwind (existing `indigo-*` = Atlas blue), Heroicons outline, `node --test` for logic tests, `@vue/compiler-sfc` for compile checks.

**Spec:** `docs/superpowers/specs/2026-12-21-ipcr-journey-bar-design.md`

## Global Constraints

- IPCR V2 only (six pages: Employee, MyUnit, DivisionChief, HR, PMT, Admin). No change to V1, the print PDF, or Monitoring pages.
- Display only: no change to workflow transitions, permissions, ratings or stored data; no new endpoints.
- Atlas blue only via existing `indigo-*` classes; no gradients, glass, blobs, or new hex colours. Status must never be colour-only (text and icon too).
- Plain JS, no TypeScript, no `@ts-check`. Heroicons from `@heroicons/vue/24/outline`.
- The bar offers exactly the actions the page's existing bottom action bar already offers for that status and viewer; it never adds a capability. The bottom bars stay.
- Must work at 390px width. Philippine locale for dates: `toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })`.
- Stage model (verbatim from spec): 1 Set targets {New Target, Returned for Revision}; 2 Supervisor review {For Review}; 3 Do the work {Targets Approved}; 4 Rating {Submitted for Rating, Rated & For PMT Review}; 5 HR / PMT review {Submitted to HR, Submitted to PMT, PMT Returned for Revision}; 6 Director signs {Approved by PMT, Director Signed}.
- Do not commit until the owner asks. Each task ends by staging by name only (never `git add -A` / `.`).

## Review Focus

- A status outside the 11 (the app's `ipcrStatusClass` also knows `Rejected`): the bar renders a neutral card with no stage marked current and does not throw.
- A record with zero items: checklist says "No rows yet" and never "0 of 0 complete".
- A returned record whose latest log has no remark text: shows "Returned for revision" with no empty quotation marks and no "undefined".
- Period closed (`isMutable` false) or Director Signed: no "Your turn" and no action buttons; shows a read-only or final note.
- An admin, HR, or non-owner viewer on a status where only others can act: never "Your turn", never an action button; a long employee name or supervisor name does not break the 390px layout.

---

## File Structure

- Create `resources/js/Utils/ipcrJourney.js` — pure logic: `STAGES`, `journeyFor`, `latestReturn`. No Vue imports (must run under Node).
- Create `resources/js/Utils/ipcrJourneyGuide.js` — pure copy: `guideFor`.
- Create `resources/js/Components/IPCRV2/IpcrV2JourneyBar.vue` — presentation, fold/pin behaviour, guide panel.
- Modify the six `resources/js/Pages/IPCRV2/*Show.vue` pages — mount the bar, map `action` keys to existing handlers.
- Create `tests/js/ipcrJourney.test.mjs`, `tests/js/ipcrJourneyGuide.test.mjs`, `tests/js/ipcrJourneyBar.compile.test.mjs`.

## Copy table (the exact strings; `{name}` = employee's formatted name, `{sup}` = supervisor's formatted name when known)

| Status | Owner | "Your turn" headline (viewer can act) | Otherwise |
|---|---|---|---|
| New Target | employee | Your turn: finalise your targets, then submit them for review. | {name} is setting their targets. |
| Returned for Revision | employee | Your turn: your targets were returned. Revise them and submit again. | Returned to {name} for revision. |
| For Review | supervisor | Your turn: review {name}'s targets. Approve them, or return them with a reason. | Employee page and `{sup}` known: Waiting on {sup} to review your targets. Otherwise: With the supervisor for target review. |
| Targets Approved | employee | Your turn: do the work and record your actual accomplishments, then submit for rating. | {name} is working on their targets. |
| Submitted for Rating | supervisor | Your turn: rate {name}'s accomplishments, then submit to PMT. | Employee page and `{sup}` known: Waiting on {sup} to rate your accomplishments. Otherwise: With the supervisor for rating. |
| Rated & For PMT Review | supervisor | Your turn: check the ratings, then submit to PMT. | Rated. Waiting for the supervisor to submit to PMT. |
| Submitted to HR | hr | (no one acts on this page) | With HR for processing. |
| Submitted to PMT | pmt | Your turn: review {name}'s IPCR. Approve it, or return it to the Division Chief with remarks. | With the PMT for review. |
| PMT Returned for Revision | supervisor | (no action offered; see Task 1 note) | Returned by PMT to the Division Chief for revision. |
| Approved by PMT | pmt | Your turn: record the Director's signature. | Approved by PMT. Waiting for the Director's signature. |
| Director Signed | none | (final) | Signed on {date}. This IPCR is final. Print the PDF below. |

Read-only suffixes (second line, only when applicable): period closed → "The rating period is closed, so this IPCR is read-only."; observer pages (`myunit`, `hr`, `admin`) → "You are viewing {name}'s IPCR."

Viewer → actor kind: `employee` with `isOwner` acts as `employee`; `division_chief` acts as `supervisor`; `pmt` acts as `pmt`; `myunit`, `hr`, `admin` and a non-owner on the employee page never act (turn `none`). Actions offered (mirror the pages' bottom bars): employee+owner+mutable: New Target → `submitReview` "Submit for Review"; Targets Approved → `submitRating` "Submit for Rating". supervisor+mutable: For Review → `returnTargets` "Return for Revision" (secondary) and `approveTargets` "Approve Targets" (primary); Submitted for Rating and Rated & For PMT Review → `submitToPMT` "Submit to PMT". pmt+mutable: Submitted to PMT → `pmtReturn` "Return" (secondary) and `pmtApprove` "Approve" (primary); Approved by PMT → `directorSign` "Director Sign". admin on Director Signed → `reopen` "Reopen" (secondary). Everything else: no actions.

---

### Task 1: Journey logic module

**Files:**
- Create: `resources/js/Utils/ipcrJourney.js`
- Test: `tests/js/ipcrJourney.test.mjs`

**Interfaces:**
- Produces:
  - `STAGES: Array<{ key: string, label: string }>` — six entries, labels exactly: Set targets, Supervisor review, Do the work, Rating, HR / PMT review, Director signs.
  - `latestReturn(statusLogs: Array<{to_status, remarks, actor?: {name}, created_at}>): { by: string|null, reason: string|null, at: string } | null` — the newest log whose `to_status` is `Returned for Revision` or `PMT Returned for Revision`, but only if it is also the log that set the current state (caller passes logs newest-first or oldest-first; the function must sort by `created_at`).
  - `journeyFor(input): { stageIndex: number|null, stages: Array<{key,label,state:'done'|'current'|'upcoming'|'returned'}>, turn: 'you'|'other'|'none', headline: string, detail: string|null, checklist: { done: number, total: number, text: string } | null, actions: Array<{key:string,label:string,tone:'primary'|'secondary'}>, returned: {by,reason,at}|null, finished: boolean }`
  - `input = { status, viewer, isOwner=false, isMutable=true, employeeName='the employee', supervisorName=null, items=[], statusLogs=[], signedAt=null }`, with `viewer` one of `employee|myunit|division_chief|hr|pmt|admin`.

- [ ] **Step 1: Write the failing tests** in `tests/js/ipcrJourney.test.mjs` (import from `../../resources/js/Utils/ipcrJourney.js`, `node:test`, `node:assert/strict`). Tests, each with the exact assertions:
  - `every one of the 11 statuses lands on the spec's stage` — table of status → stageIndex 0,0,1,2,3,3,4,4,4,5,5 for New Target, Returned for Revision, For Review, Targets Approved, Submitted for Rating, Rated & For PMT Review, Submitted to HR, Submitted to PMT, PMT Returned for Revision, Approved by PMT, Director Signed; and `stages[i].state` is `done` before, `current` at, `upcoming` after (Director Signed marks stage 6 `done`, `finished` true).
  - `the owner is told it is their turn, with the exact headline from the copy table`: viewer `employee`, `isOwner` true, status `Targets Approved` → `turn 'you'`, headline equals the table string, `actions` equals `[{key:'submitRating',label:'Submit for Rating',tone:'primary'}]`.
  - `supervisor sees approve and return on For Review`: viewer `division_chief` → actions keys `['returnTargets','approveTargets']` (that order), `{name}` replaced with the passed employee name.
  - `employee waiting on a named supervisor`: viewer `employee`, `isOwner` true, status `For Review`, `supervisorName: 'Dr. Ana Reyes'` → turn `other`, headline `Waiting on Dr. Ana Reyes to review your targets.`, `actions` `[]`; with `supervisorName` null → `With the supervisor for target review.`
  - `observers never act`: for each of `myunit|hr|admin` and each of the 11 statuses, `turn !== 'you'` and `actions.length === 0` except `admin` + `Director Signed` → exactly one action `reopen`.
  - `a closed period or a signed IPCR offers nothing`: `isMutable:false` with owner/Targets Approved → `turn 'none'`, `actions []`, detail contains `read-only`; status `Director Signed` with `signedAt:'2026-12-20'` → headline `Signed on December 20, 2026. This IPCR is final. Print the PDF below.`
  - `returned states carry the reason, and a blank remark never prints "undefined" or empty quotes` (Review Focus 3): logs with `remarks:'Fix the targets'` → `returned.reason === 'Fix the targets'`, `returned.by` the actor name; logs with `remarks:null` → `returned.reason === null`; assert no field of the result stringifies to contain `undefined`.
  - `unknown status is neutral` (Review Focus 1): status `Rejected` → `stageIndex null`, every stage `upcoming`, headline `This IPCR is {status}.` style neutral text (assert non-empty, no throw), `actions []`.
  - `checklist counts rows missing an actual accomplishment, and says so honestly with no rows` (Review Focus 2): 3 items with 1 empty `actual_accomplishment` at `Targets Approved` for the owner → `checklist {done:2,total:3,text:'2 of 3 rows have an actual accomplishment'}`; `items:[]` → `checklist.text === 'No rows yet'`; viewers who are not acting owners get `checklist null`.
  - `PMT Returned for Revision offers no action to anyone and a neutral headline` per the copy table.
- [ ] **Step 2: Run** `node --test tests/js/ipcrJourney.test.mjs` — expect FAIL (module not found).
- [ ] **Step 3: Implement** `ipcrJourney.js` per the interfaces, the copy table and the actor/action rules above. Keep the status→stage and status→owner mapping as one frozen table at the top of the file. Replace `{name}`/`{sup}` by simple string substitution. Format `signedAt` with `en-PH` long date, using `new Date(signedAt + 'T00:00:00')` when it is a bare date and `new Date(signedAt)` otherwise.
- [ ] **Step 4: Verify the PMT-return note.** Read `DivisionChiefIpcrV2Controller` and `PMTIpcrV2Controller` and confirm no existing page lets anyone act on `PMT Returned for Revision`. If one does, add that action and its exact headline to the copy table and the tests; if not, leave the neutral headline and tell the owner in the final report that PMT-returned IPCRs have no visible next step on any page.
- [ ] **Step 5: Verify the Returned-for-Revision resubmit gap.** Read `EmployeeIpcrV2Controller::submitReview` and the Employee page's bottom bar. The page only offers "Submit for Review" at `New Target`. If the controller allows resubmitting from `Returned for Revision` but the page has no button, do NOT add one here; keep the Returned headline's "submit again" only if a button exists, otherwise change that headline to "Your turn: your targets were returned. Revise them with your supervisor's remarks in mind." and report the gap to the owner.
- [ ] **Step 6: Run** `node --test tests/js/ipcrJourney.test.mjs` — expect PASS. Stage `resources/js/Utils/ipcrJourney.js tests/js/ipcrJourney.test.mjs`.

### Task 2: Guide copy

**Files:**
- Create: `resources/js/Utils/ipcrJourneyGuide.js`
- Test: `tests/js/ipcrJourneyGuide.test.mjs`

**Interfaces:**
- Consumes: nothing from Task 1 beyond the viewer and status vocabulary.
- Produces: `guideFor({ status: string, viewer: string, isOwner?: boolean }): { title: string, steps: string[], tips: string[] }`. Never returns empty `steps` (unknown status and unknown viewer fall back to a general "How the IPCR works" guide).

- [ ] **Step 1: Write the failing tests:** (a) for all 6 viewers × 11 statuses `steps.length >= 2` and every string non-empty and free of `undefined`/`{`; (b) the employee guide at `Targets Approved` mentions the words `accomplishment` and `Submit for Rating`; (c) the supervisor guide at `For Review` mentions `Approve` and `Return for Revision`; (d) the PMT guide at `Approved by PMT` mentions `Director`; (e) unknown status returns the general guide with title `How the IPCR works`.
- [ ] **Step 2: Run** `node --test tests/js/ipcrJourneyGuide.test.mjs` — expect FAIL.
- [ ] **Step 3: Implement** `guideFor`: copy keyed by viewer kind (employee-owner, supervisor, pmt, observer) and stage, 2–5 plain-language steps each ("Click a row to open it", "Use the Print PDF button for the official copy"), plus a `tips` list per stage (for example the PIN reminder: "You will be asked for your signing PIN"). Use only buttons that really exist on the pages: Print PDF, Sync from Employee Functions (employee), Submit for Review/Rating, Approve Targets, Return for Revision, Submit to PMT, Approve, Return, Director Sign, Reopen.
- [ ] **Step 4: Run** the test — expect PASS. Stage the two files.

### Task 3: Journey bar component (static view)

**Files:**
- Create: `resources/js/Components/IPCRV2/IpcrV2JourneyBar.vue`
- Test: `tests/js/ipcrJourneyBar.compile.test.mjs`

**Interfaces:**
- Consumes: `journeyFor`, `STAGES` (Task 1), `guideFor` (Task 2).
- Produces: component `IpcrV2JourneyBar` with props `status: String`, `viewer: String`, `isOwner: Boolean`, `isMutable: Boolean` (default true), `employeeName: String`, `supervisorName: String|null`, `items: Array` (core + support), `statusLogs: Array`, `signedAt: String|null`, `busy: Boolean`; emits `action(key: string)`.

- [ ] **Step 1: Write the failing test** `ipcrJourneyBar.compile.test.mjs`: use `@vue/compiler-sfc` (`parse` + `compileScript` + `compileTemplate`) to compile `IpcrV2JourneyBar.vue` and assert zero errors; assert the template contains an element with `aria-label="IPCR progress"`, six stage items rendered via `v-for` over `journey.stages`, and a button that emits `action`. (Same helper will compile the six pages in Task 5.) Run it — expect FAIL (file missing).
- [ ] **Step 2: Implement the card** using the Layout-A mockup (`.superpowers/brainstorm/.../ipcr-journey-layouts-v2.html`, option A): `AppCard`-style white card, title "IPCR progress" with the status pill and "Step N of 6"; stepper (`ol`, `aria-label="IPCR progress"`, each step `aria-current="step"` when current, a check icon for done, a number otherwise, labels visible from `sm` up; below `sm` show only the current stage's name beside "Step N of 6"); the next-step box (`bg-indigo-50`, left `border-indigo-600`; red tint with `ExclamationTriangleIcon` for `returned`, showing `returned.by` and the reason in plain text only when present); the checklist line; action buttons using `AppButton` (`primary` and `secondary` variants) disabled while `busy`; text "Waiting" state uses `ClockIcon`, final state `CheckBadgeIcon`.
- [ ] **Step 3: Add the guide panel** below the next-step box: a "How this page works" `button` with `aria-expanded`, revealing `guideFor(...)` as a numbered list plus a tips list. Closed by default for now (persistence arrives in Task 4).
- [ ] **Step 4: Run** the compile test — expect PASS. Stage the component and test.

### Task 4: Fold, pin and remember

**Files:**
- Modify: `resources/js/Components/IPCRV2/IpcrV2JourneyBar.vue`

**Interfaces:**
- Consumes: the component from Task 3.
- Produces: same props/emits; new behaviour only.

- [ ] **Step 1: Extend the compile test** to assert the template has a `ref="sentinel"` element and a second, slim bar element guarded by `v-if="pinned"` that renders a compact stepper plus the headline on one line.
- [ ] **Step 2: Run** the test — expect FAIL.
- [ ] **Step 3: Implement:** an `IntersectionObserver` on a zero-height sentinel above the card sets `pinned` when the card has scrolled out of view; the slim bar is `fixed` under the app header (use the same top offset the layout's header uses; read `AdminLayout.vue` for it), `z` below modals, `role="status"`, and shows: six small dots, the current stage name, the one-line headline truncated with `truncate`, and the primary action button if present. Disconnect the observer in `onBeforeUnmount`. Remember the guide's open/closed state in `localStorage` key `ipcr-journey-guide-open`, defaulting to closed, guarded for storage errors (private mode). The card itself gets a "Hide details" toggle that collapses it to the stepper only, remembered under `ipcr-journey-collapsed`.
- [ ] **Step 4: Run** the compile test — expect PASS. Stage the component and test.

### Task 5: Mount on the six pages

**Files:**
- Modify: `resources/js/Pages/IPCRV2/EmployeeIpcrV2Show.vue`, `MyUnitIpcrV2Show.vue`, `DivisionChiefIpcrV2Show.vue`, `HRIpcrV2Show.vue`, `PMTIpcrV2Show.vue`, `AdminIpcrV2Show.vue`
- Test: `tests/js/ipcrJourneyBar.compile.test.mjs` (extend)

**Interfaces:**
- Consumes: `IpcrV2JourneyBar` (Tasks 3–4); each page's existing handlers.
- Produces: nothing new for other tasks.

- [ ] **Step 1: Extend the compile test** to compile all six pages with zero errors and assert each page's template contains `<IpcrV2JourneyBar` with a `viewer="..."` of `employee`, `myunit`, `division_chief`, `hr`, `pmt`, `admin` respectively. Run — expect FAIL.
- [ ] **Step 2: Mount the bar** directly under `<FlashMessage>` (or the page header if there is none), passing `:status="ipcr.status"`, `:is-mutable` from the page's own prop where one exists (Employee, DivisionChief, PMT; `true` elsewhere), `:employee-name="ipcr.user?.formatted_name"`, `:items="[...(ipcr.core_items ?? []), ...(ipcr.support_items ?? [])]"`, `:status-logs="ipcr.status_logs ?? []"`, `:signed-at="ipcr.director_signed_at"`, `:busy="isSubmitting"` where the page has `isSubmitting`. Employee page also passes `:is-owner="isOwner"` and `:supervisor-name="supervisor?.formatted_name"`. Add a small `onJourneyAction(key)` function per page that calls the existing handler for the keys it can receive: Employee `submitReview`→`submitForReview`, `submitRating`→`submitForRating`; DivisionChief `returnTargets`→`disapproveTargets`, `approveTargets`→`approveTargets`, `submitToPMT`→`submitToPMT`; PMT `pmtReturn`→`returnForRevision`, `pmtApprove`→`approve`, `directorSign`→`directorSign`; Admin `reopen`→`reopen`. Read each page first and use the real handler names; if a handler name differs, use the real one. Leave every existing button, the header status pill and the timeline as they are.
- [ ] **Step 3: Backend prop check.** The bar needs `ipcr.status_logs`, `ipcr.core_items`, `ipcr.support_items` and `ipcr.director_signed_at` on all six pages. Every show controller already loads `statusLogs.actor`; add one PHP test per role to the matching existing `tests/Feature/IPCRV2/*ControllerTest.php` (follow that file's setup pattern) asserting the Inertia page's `ipcr.status_logs` is present. Run each file one at a time (shared test DB): `docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && OTEL_SDK_DISABLED=true MAIL_MAILER=array QUEUE_CONNECTION=sync DB_DATABASE=bugsaymis_test_cc php -d memory_limit=2G vendor/bin/phpunit tests/Feature/IPCRV2/<File>.php"` — expect PASS. If a role's controller does not expose `status_logs`, add `'statusLogs.actor'` to that controller's `with([...])` (nothing else).
- [ ] **Step 4: Run** `node --test tests/js/*.test.mjs` — expect PASS. Stage the six pages, the test files, and any controller touched.

### Task 6: Verify in the browser and report

**Files:** none (verification); fix defects in the files above.

- [ ] **Step 1: Build check.** Run `npm run build` in the dev container if it works; if it cannot run (it has not been run in this environment before), say so in the report and rely on the compile tests.
- [ ] **Step 2: Visual check.** Use the owner's preview recipe (memory note `ui_preview_without_login`: Vite preview plus a stubbed session) to screenshot the Employee page at 1280px and 390px for: a `Targets Approved` record, a `For Review` record, a returned record with a reason, and a `Director Signed` record. Confirm: no horizontal scroll at 390px, long names truncate, the slim bar appears after scrolling and does not cover modals, the returned state is red with text, and the guide opens and remembers its state on reload.
- [ ] **Step 3: Regression.** Run the IPCR V2 PHP folder in the background (`tests/Feature/IPCRV2`, one phpunit at a time) — expect all green; run `node --test tests/js/*.test.mjs` — expect all green.
- [ ] **Step 4: Report** to the owner: what shipped, the answers to the Task 1 notes (PMT-returned and Returned-for-Revision gaps, if real), and the click-tests owed after deploy (all six roles, 390px). Do not commit or merge until the owner asks.
