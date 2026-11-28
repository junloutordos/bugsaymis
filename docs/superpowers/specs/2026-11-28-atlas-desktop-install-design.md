# Atlas installable desktop app (PWA) — design

Approved by the owner 2026-11-28.

## Intent
Employees can install Atlas on Windows and macOS computers after logging in, and open it from the Start menu, taskbar or Dock in its own window.

## Non-goals / anti-goals
- No native installer (.exe/.dmg), tray, auto-start or hardware access.
- No offline use and no page caching (risk: stale records, private data left on shared computers).
- No install offer for students or parents, or on phones and tablets.
- No change to the AtlasGo mobile app icon.
- No database change, no new packages.

## Approaches
| Approach | Trade-off |
|---|---|
| **A. PWA (picked)** | About a day. Normal deploys update it. No signing. Safari cannot be prompted from a web page. |
| B. Tauri | Real installer, but Google blocks embedded sign-in, and it needs an updater, Apple notarization and a Windows certificate. |
| C. Electron | Same costs as B. |

## Decided
1. **Manifest:** name "Atlas", standalone window, start page `/dashboard`.
2. **Colour:** Atlas blue `#0088F0` in the manifest and in the `theme-color` meta in `app.blade.php` (replaces navy `#0A2A5E`; the meta is shared with phones and the student portal).
3. **Icons:** 192px and 512px, white background, logo moved 3% of logo width left (optical centring; the artwork is unchanged). A separate maskable version with a smaller logo, same adjustment, nothing cut off by the safe zone.
4. **Install offer:** non-blocking corner card after login, so it does not stack on What's New or the approval reminder. "Not now" hides it for 30 days. An "Install desktop app" item stays in the user menu.
5. **Per browser:** Chrome/Edge get an Install button with the browser's confirmation. Safari on macOS Sonoma+ gets "File → Add to Dock" instructions with an "Already installed" choice. Firefox and older Safari are told to use Chrome or Edge. Nothing is offered when Atlas is already running as an app.
6. **Server:** add `atlas-sw.js` to the no-cache rule in `docker/nginx-app.conf`.
7. **Verification:** install, Google login, passkeys, notifications, PDF previews, printing, downloads, new-window links. Windows needs a real machine (owner or colleague).
8. **Release:** only when the owner says.

## Left to the builder
File layout, browser detection, where state is stored, card wording.
