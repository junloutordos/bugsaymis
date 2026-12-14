# Digital walk-in queue (SWR-2026-0039)

Mockups: `docs/superpowers/mockups/swr-0039-queue/`. Approved 2026-12-14, including "I am on my way",
today's figures on the counter and one "Done, call next" button. No merge or push without the owner's word.

## Rules
- A **line** (Registrar `R`, Cashier `C`) holds the tickets; **windows** belong to a line and call the next one.
- Joining needs the code shown on the TV or counter: HMAC of the display key and a 5-minute step; the current and previous step are accepted.
- No name or account. One active ticket per phone (encrypted cookie).
- Wait estimate only after 3 clients are done that day on the line.
- Phone updates by polling every 4 s; Web Push covers a locked screen; push endpoints limited to the browser vendors' hosts.
- Limits are keyed by ticket or address with their own names (campus Wi-Fi shares one address).

## Tasks
1. Lines: migration (unshipped, edited in place), models, QueueDesk, settings.
2. Phone ticket: join, live page, on my way, leave; counter and TV; guides.
3. Web Push for "your turn" and "almost your turn".
