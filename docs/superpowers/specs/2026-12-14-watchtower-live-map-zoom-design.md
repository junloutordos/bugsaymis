# Live Access: zoomable street map (approved 2026-12-14)

**Intent:** zoom the WatchTower Live Access map and see streets when zoomed, with a polished look.

**Approach:** Leaflet with OpenStreetMap tiles (both already used in Atlas; no key, no fee). CARTO was considered
(cleaner tiles) and dropped until its terms are checked.

- Zoomed out: the province map and animated lines, as before. No tiles are requested below zoom 9.
- Zooming in: provinces fade to outlines and muted streets appear (dark in night mode).
- Controls: zoom, Campus / Caraga / Philippines, fullscreen, scale bar. Wheel zooms after a click on the map.
- The 15-second refresh never moves the view. Replay, filters and person cards keep working.
- Off-campus places stay city-level and get a shaded 10 km "approximate area". No new location data is collected.
- The campus marker uses the active geofence zone within 20 km of the configured point, else the config value.

**Also (separate release):** `/atlas/watchtower` returned 500 on full load because the bundler left the page out
of the Vite manifest. `App\Support\PageViteEntry` leaves such a page out of the document's Vite entries.
