# Live Access: campus pin and Cloud flow (approved 2026-12-14)

**Campus pin:** 8.96917, 125.59471 (`config/watchtower.php`), the school as OpenStreetMap maps it (way 909499082).
The punch geofence and Wikipedia give a point about 920 m away; the map no longer reads the geofence.

**Cloud flow:** a Map | Cloud flow switch. People by place → Cloudflare → load balancer → app servers →
database, cache, file storage. Flow diagram chosen over arcs on the map and a 3D globe.

- Sources come from the live snapshot, so its small-group and no-name rules carry over.
- `atlas/watchtower/cloud-flow`: per-minute CloudWatch figures (cached 60 s), gated like Live Access.
- Status: balancer warns on any 5xx or p99 >= 2 s, fails at 1% errors or p99 >= 5 s; CPU warns at 70%, fails at 90%.
  Nothing recent is "unknown", never healthy. Cloudflare, cache and storage carry no figures.
- Dots illustrate activity, not single requests. Pause, full screen, night mode, vertical on phones,
  paused at start for reduced motion.
