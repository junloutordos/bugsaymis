# Login page refresh: design

Look approved by Junlou on 2026-12-25 from screenshots, after several rounds.

**Why:** the login page should look cleaner, more modern and recognisably PSHS-CRC.

## Approaches
1. Full campus scene filling the page: built first, rejected on sight.
2. **Previous split page with the campus as a faint background (picked).**

## Computers and laptops (above 860px)
- Blue panel: PSHS emblem (no lettering, no white tile) with the school and campus name, node graphic, headline and a
  two-line description on one left edge. The academic building sits along the bottom at 16% opacity, flag included.
- White panel: Atlas mark, "Sign in to Atlas", rounded "Continue with Google" button, footer links.
- The "@crc.pshs.edu.ph only" badge is removed. The server still refuses other accounts.

## Phones and upright tablets (860px and below)
- One full blue screen: emblem with "PSHS-CRC" and Get AtlasGo on top, Atlas logo, headline and the same button in the
  centre, campus and links at the bottom. "Sign in to Atlas" stays for screen readers.
- Sideways phones hide the Atlas logo so everything fits on one screen.

## Also
- Footer year is automatic. The button is usable again after pressing Back from Google.
- Art: `public/images/login/campus-facade.svg` (opacity is inside the file) and `pshs-emblem.png`, resized from
  `public/images/pshslogo.png`. The holiday art is untouched.
- Not in scope: sign-in logic, MFA pages, database, AtlasGo. Single look, no dark mode.
