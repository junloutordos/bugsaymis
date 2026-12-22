# Page-shaped skeleton loading — design

Date: 2026-12-22. Branch: `devoct2026`. Status: option B and all three phases approved in chat; this document awaits sign-off. No product code has changed.

## Intent

Loading screens across Atlas should look premium and modern, not like a generic skeleton. A person should see the outline of the page they are going to, in the Atlas colours, and should never lose their place while filtering the page they are on.

## Goals

- The skeleton matches the kind of page being opened.
- Filtering, searching, sorting and paging keep the current content on screen.
- One loading style across staff pages and the Student Portal, correct in day and night mode.

## Non-goals

- Loading page data in pieces (Inertia deferred props). Possible later, for the few slowest pages.
- Restyling tables, cards or page layouts themselves.
- The saving/processing overlay (`AppLoadingOverlay`) and button spinners stay as they are.
- `GuestLayout`, `AuthenticatedLayout` and public pages are left alone, except hand-made pulse blocks moving to the shared block.

## Anti-goals

- No gradient text, glass effects or decorative blobs. The look is quiet, brand-tinted and indigo-dominant.
- No hand-written shape for each of the ~780 pages.
- No layout jump between skeleton and page, as far as a generic shape allows.

## How it works today

- `Components/PageSkeleton.vue` has `table`, `form` and `cards` shapes. `AdminLayout.vue` passes no type, so every page shows the table. It also teleports the Atlas logo loader over the page.
- Its shimmer uses fixed light hex colours, which night mode cannot remap.
- `AdminLayout.vue` shows it for any non-async GET that lasts over 150 ms (`Composables/pageSkeleton.js`), including same-page filter reloads, and unmounts the page content while it shows.
- No page uses a persistent layout: each page renders its own `AdminLayout`, so the layout is rebuilt when the page component changes.
- `AppTable.vue` has its own pulse rows. 28 files have hand-made `animate-pulse` markup (not all of it is loading state). 76 files show "Loading…" text.
- `StudentPortalLayout.vue` has no skeleton.

Findings come from reading the code. None were reproduced in a browser.

## Approaches

| Approach | What it gives | Trade-off |
|---|---|---|
| A. Restyle only | Better shimmer and colours | Fast, but every page still looks like a table |
| **B. Page-shaped system (chosen)** | Shapes that match the destination, used app-wide | Moderate work, frontend only |
| C. B plus deferred data | Page appears at once, slow parts fill in | Backend changes page by page |

B was chosen: it fixes what people see and the filtering problem without touching the backend.

## Design

### Phase 1: foundation

**Shared block.** One component (`SkeletonBlock`) or one global class, used by everything below.
- Colours come from the theme's utilities or CSS variables, never fixed hex, so night mode works.
- A soft brand-tinted sweep that reads as one movement across the page, not many separate blinks. It must work on iOS Safari.
- With reduced motion, blocks are static.

**When the skeleton shows.** The decision stays in `Composables/pageSkeleton.js` as pure functions.
- Full skeleton: a non-async GET to a **different path**.
- Same path (query string only changes): no skeleton. Content stays, dims slightly, and a thin progress line shows at the top of the content area after the same delay. Content stays clickable and focus is not moved.
- Non-GET and async visits: unchanged, nothing from this system.

**Timing.** Show after 150 ms. Once shown, keep it at least 300 ms. Because the layout is rebuilt on page change, the "shown since" state has to live outside the layout instance. Errors, cancellations and redirects must always clear it.

**Logo.** Remove the Atlas logo loader from `PageSkeleton`. It stays on `AppLoadingOverlay`.

### Phase 2: page shapes

Shapes: `dashboard`, `list`, `detail`, `form`, `cards`, `calendar`, `chat`.

**Picking the shape** from the destination path, in this order:
1. A short override list for pages the rules get wrong.
2. Path rules: a dashboard path → `dashboard`; ends in `create` or `edit` → `form`; ends in an ID → `detail`; calendar and chat paths → their own.
3. Otherwise `list`, the most common kind.

**Title.** When the destination is in the sidebar menu (`Layouts/navigation.js`), show its real label as the heading. Otherwise show a title block.

**Sizing.** Each shape uses the same widths, padding, radius and card surface as real pages, and collapses correctly at 390 px.

```
dashboard                       list
[Title]                         [Title]                 [button]
[stat][stat][stat][stat]        [search      ][filter][filter]
[ chart            ][ list ]    [ head ─────────────────────── ]
[                  ][ list ]    [ row  ─────────────────────── ] x8

detail                          form
(o) Name ▭▭▭▭                   [Title]
[tab][tab][tab]                 ┌ label ▭▭   label ▭▭ ┐
[label/value] [label/value]     │ label ▭▭▭▭▭▭▭▭▭▭▭▭▭ │
[label/value] [label/value]     └          [save] [x] ┘
```

`cards` is a grid of equal cards, `calendar` a toolbar over a month grid, `chat` a conversation list beside a message pane.

### Phase 3: consistency

- `AppTable` loading rows and mobile cards use the shared block.
- Hand-made loading pulses move to the shared block. Pulses that signal status (live dots, "generating" labels) stay.
- "Loading…" text becomes a skeleton where a whole panel or list is waiting. Inline and button text stays.
- `StudentPortalLayout` gets the same timing and same-path behaviour, with shapes sized for its narrower column.

## Checks

- `npm run test:js` passes. `tests/js/pageSkeleton.test.mjs` grows to cover same path vs different path, shape picking and timing, and its source check on `AdminLayout` is updated to match.
- `npm run lint` and `npm run build` pass.
- Each phase is viewed at desktop and 390 px, day and night. Dev sign-in is Google-only, so this uses the Vite preview harness for screenshots; a signed-in click-through is for Junlou.
- Specifically: typing in a search box on a filtered list keeps focus on a slow connection.

## Delivery

Three commits or more, one phase at a time, on `devoct2026`. No push, merge to `main` or deploy until Junlou says so.

## Calls made here, open to change

1. "Same page" means same path; only the query string differs.
2. The 300 ms minimum can delay a fast page by up to 300 ms in exchange for no flash.
3. `list` is the fallback shape.
4. Shapes are picked from the URL, not declared by each page.

## Left to the builder

Sweep technique, exact tints and durations, component file layout, and the contents of the override list.
