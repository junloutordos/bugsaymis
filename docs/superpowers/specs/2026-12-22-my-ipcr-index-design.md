# My IPCR index — design (approved 2026-12-22)

**Intent:** an employee opening `/employee-ipcr-v2` sees at once where their IPCR stands, what to do next, and by when.

**Non-goals:** no database or workflow changes; submitting and signing stay on the detail page; no charts or dashboard.

## Approaches
- A. Polish only: lowest risk, no more informative.
- **B. Current-period card + history table (chosen):** answers "what do I do now" without rearranging the page.
- C. Dashboard with trend and timeline: too much for the few records each person has.

## Design
1. **Card** for the period marked current (else the newest open one; the picker switches periods): status, six progress steps, headline from `journeyFor`, reviewer name, return reason in full, targets and accomplishment counts, period dates, HR deadline, pending function requests, Continue button.
2. **No record yet:** core and support function counts, what blocks generating (no functions, core weights not 100, period closed), Generate button. No open period: say so.
3. **History:** adjectival rating, last update, shared status colours (`ipcrStatusClass`), search only above 10 records, labelled rating on phones.
4. **Fixes:** no delete on a closed period; search resets to page 1; return remarks readable without hover; picker defaults to the current period.
5. **Wording:** title "My IPCR", plain-language subtitle.

## Constraints
Polish in the existing style (navy text, no AI-template look), usable at 390px and in night mode. Show a screenshot of the card before building the history changes.

## Left to the builder
Exact spacing, copy and prop shapes.
