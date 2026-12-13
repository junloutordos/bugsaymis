// Pure layout and filter helpers for the WatchTower Live Access map.

const lastSeen = (person) => Math.max(0, ...person.devices.map((d) => d.last_activity))

/** Which avatars to draw at a marker: active people first, then the most recent; the rest become "+N". */
export function visibleAvatars(people, max) {
  const sorted = [...people].sort((a, b) => (a.state === b.state ? lastSeen(b) - lastSeen(a) : a.state === 'active' ? -1 : 1))
  return { shown: sorted.slice(0, max), more: Math.max(0, sorted.length - max) }
}

/** Points evenly around a marker. They are a neat arrangement, not positions of people. */
export function ringPositions(count, radius) {
  return Array.from({ length: count }, (_, i) => {
    const angle = (i / count) * Math.PI * 2 - Math.PI / 2
    return { x: Math.cos(angle) * radius, y: Math.sin(angle) * radius }
  })
}

/** Apply the place / device / module filters. Each place gets `shown`: how many people match. */
export function filterPlaces(places, { placeKey = null, device = null, module = null } = {}) {
  return places
    .filter((place) => !placeKey || place.key === placeKey)
    .map((place) => {
      const limits = []
      if (device) limits.push(place.devices?.[device] ?? 0)
      if (module) limits.push(place.modules?.[module] ?? 0)
      const shown = limits.length ? Math.min(...limits) : place.staff + place.students + place.parents
      const people = (place.people ?? []).filter((p) =>
        (!device || p.devices.some((d) => d.device === device)) && (!module || p.devices.some((d) => d.module === module)))
      return { ...place, people, shown }
    })
    .filter((place) => place.shown > 0)
}

/** Nudge markers apart so their avatars stay readable. Earlier points win (the campus goes first). */
export function spreadMarkers(points, minDistance) {
  const placed = []
  const crowdedBy = (at) => placed.find((o) => Math.hypot(at.x - o.x, at.y - o.y) < minDistance - 0.5)
  for (const point of points) {
    let candidate = { x: point.x, y: point.y }
    const first = crowdedBy(candidate)
    if (first) {
      // Move away from whoever is in the way, keeping the direction it already lies (west stays west).
      const heading = point.x === first.x && point.y === first.y ? Math.PI : Math.atan2(point.y - first.y, point.x - first.x)
      for (let step = 0; step < 200 && crowdedBy(candidate); step++) {
        const turn = Math.ceil((step % 13) / 2) * 0.5 * (step % 2 ? 1 : -1)
        const radius = minDistance * (1 + Math.floor(step / 13) * 0.5)
        candidate = { x: first.x + Math.cos(heading + turn) * radius, y: first.y + Math.sin(heading + turn) * radius }
      }
    }
    placed.push(candidate)
  }
  return placed
}

/** The feed rows that match the same filters as the map. */
export function filterFeed(feed, { placeKey = null, device = null, module = null } = {}) {
  return feed.filter((row) => (!placeKey || row.place_key === placeKey) && (!device || row.device === device) && (!module || row.module === module))
}
