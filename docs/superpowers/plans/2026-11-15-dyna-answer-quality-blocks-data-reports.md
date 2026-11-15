# Dyna answer quality, rich blocks, data coverage and reports

Approved by Junlou 2026-11-15: phases A, B, C, D in order; all reports (print and PDF); every employee may ask about their own data; keep GPT-6 Sol.

**Why:** answers were vague and unstructured. Causes found: the prompt asked for "natural prose, short"; steps from the Help library (348 guides, 982 steps, 28 approval flows) were paraphrased by the model instead of shown; 20 of 30 tools were leaders-only so staff could ask almost nothing about data; no path to the 208 report/export/print routes.

## Phase A: answer quality
- A1 Prompt response standard (lead with the answer; numbered steps with exact UI labels and the page link; tables for 3+ comparable rows with period and totals; next step; say exactly what is missing).
- A2 `search_help` returns the whole matching guide (every step, tip, flow), not a trimmed slice.
- A3 `php artisan dyna:eval`: ~40 golden questions (English and Taglish) run through the real orchestrator with any model; scores tool use and answer shape; prints a table. Not part of PHPUnit (needs live Bedrock).

## Phase B: rich blocks (Atlas draws them, not the model)
- B1 Pipeline: a tool may return `ui` (one block or a list). The orchestrator removes it from what the model sees, emits a `block` event, stores it on the assistant message (`dyna_messages.blocks`), and tells the model a card was shown (so it adds only a lead-in, the takeaway and the next step).
- Block types: `guide` (numbered stepper + tip + optional flow + open-page button), `flow` (approval diagram), `table` (columns, rows, totals, copy, CSV), `metrics` (figures with change), `report` (open / PDF / Excel / print actions).
- B2 Vue components for each block; history reload shows stored blocks.
- B3 `search_help` and `explain_module` emit `guide` / `flow` blocks.

## Phase C: data coverage
- C1 Table/metrics builders for tools.
- C2 Self-service tools open to every Dyna user, each scoped to the signed-in person: my leave credits, my leave applications, my DTR status, my approvals queue, my IPCR status (more by demand).
- Every tool returns rows + totals + the definition of its numbers.

## Phase D: reports
- D1 Report catalog generated from the application's own GET routes named report/export/print/pdf/download (208), grouped by module, filtered by the same role/permission middleware the page uses (`DynaRouteGuard`).
- D2 `find_report` tool: describe what you need, get a `report` block with the permitted pages/downloads; curated direct links (with date range / division) for the most used reports; the module's own page remains the place filters are set when a report needs record ids.

## Rules
Same permission model as before (tool filter + re-check), no multipart, additive migrations, stage by path, branch `devoct2026`, no push/deploy without Junlou's word.
