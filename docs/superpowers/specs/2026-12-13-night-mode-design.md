# Night mode (dark theme), staff side — design

2026-12-13. Look approved from preview screenshots (dashboard, leave table, leave form, popup, phone).

## Intent
Some users asked for a night mode. It should look premium: deep Atlas navy layers, thin borders, no glows
or gradients. Light stays the default and must look exactly as it does today.

## Goals
- A Light / Dark / System choice in the top bar, saved to the user's account, labelled "Beta".
- Staff pages readable and consistent in dark, at desktop and at 390px.
- No flash of white when a dark-mode page loads.

## Non-goals (first release)
Student portal, sign-in and other signed-out pages, public/verify pages, kiosks, print pages, PDFs, emails,
the mobile apps, changing the PWA manifest.

## Anti-goals
- Light mode changing in any way.
- Anything printed or exported coming out dark.
- A signature or QR code that cannot be read.

## Approaches
1. **Theme the colour system (chosen).** Tailwind colours become CSS variables with separate dark values for
   backgrounds, text and borders. Most screens change without edits. Custom colours need hand work.
2. `dark:` classes page by page. Most control; about 1,000 files, and every new page can forget it.
3. CSS invert filter. A few lines; distorts photos, logos and status colours. Rejected.

## Design

### Colours
| Role | Dark value |
|---|---|
| Page | `#0B1220` |
| Card / `bg-white` | `#111A2C` |
| Raised (`slate-100`) | `#1C2740` |
| Borders (`slate-100/200/300`) | `#202C46` / `#27344F` / `#34446A` |
| Text (`slate-900/800/700/600/500/400`) | `#EEF3FA` `#E2E9F4` `#CBD5E6` `#AEBBD1` `#93A1BA` `#7D8DAA` |
| Filled buttons | unchanged (`#0068D6`) |
| Links (`indigo-600` text) | `#3FA8F6` |

Status hues: tints are the 500 shade mixed into the card colour; text moves to the light end of the same hue.
`text-white` never changes. Normal text must reach 4.5:1 contrast on the card colour.

White with opacity below 50% (`bg-white/10` on coloured headers) stays white; 50% and above (sticky bars,
frosted panels) follows the card colour.

Dark values apply on screen only, so the browser's Print always gets the light colours. A `.theme-light`
class forces light on one block: signatures, QR codes, document editor surface, anything exported.

The new variant for dark-only styles is `night:`. Tailwind's `dark:` keeps its current behaviour
(follows the operating system) so the Welcome, Developer and Login pages do not change.

### Preference
- `users.appearance`: nullable, `light` | `dark` | `system`; null means light.
- Saved by `PUT /profile/appearance`. Employee accounts only. Blocked while viewing as another user.
- Signed-out, second-factor, student and view-as screens are always light.

### Where it applies
One list of page-name patterns in `config/appearance.php` marks pages that are always light. The server uses
it for the first paint; the browser receives the same list for in-app navigation.

## Calls made here that you can overrule
- View-as sessions show light, so nobody changes another person's setting.
- No separate on/off switch for the feature: the default is Light, so nobody gets dark without choosing it.
- Print-preview pages stay light on screen too, because they show what will be printed.
- The version bump and the staff announcement happen at release, outside this work.

## Left to the builder
Exact hue mix percentages, and per-page fixes found during the sweep.
