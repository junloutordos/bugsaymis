// Layout and counting rules for the WatchTower "Cloud flow" picture.

const MAX_SOURCES = 4 // campus and the busiest places; the rest share one box
const NARROW = 760

export const dotsFor = (people) => (people > 0 ? Math.min(6, Math.ceil(Math.sqrt(people))) : 0)

const sum = (values) => values.reduce((a, b) => a + b, 0)
const count = (place) => place.staff + place.students + place.parents

/** Where the traffic comes from, built from the live snapshot so its small-group rule carries over. */
export function sourcesFrom(data) {
  const places = [...(data.places ?? [])].sort((a, b) => Number(b.campus) - Number(a.campus) || count(b) - count(a))
  const shown = places.slice(0, MAX_SOURCES)
  const sources = shown.map((p) => {
    const handheld = (p.devices?.mobile ?? 0) + (p.devices?.tablet ?? 0)
    return { key: p.key, label: p.campus ? 'Campus' : p.label.split(',')[0], campus: p.campus, people: count(p), mobile: Math.min(1, handheld / count(p)) }
  })
  const rest = sum(places.slice(MAX_SOURCES).map(count))
    + (data.other?.students ?? 0) + (data.other?.parents ?? 0) + (data.unknown ?? 0)
    + sum((data.outside_ph ?? []).map((c) => c.count))
  if (rest > 0) sources.push({ key: 'other', label: 'Other places', campus: false, people: rest, mobile: 0 })

  return sources
}

const STAGES = ['cloudflare', 'balancer', 'app']
const STORES = ['database', 'cache', 'storage']

/**
 * Boxes (centre x/y, size) and the curves between them: left to right when wide, top to bottom when narrow.
 */
export function layout(width, sourceKeys) {
  const vertical = width < NARROW
  const nodes = {}
  const h = 60
  let height

  if (vertical) {
    // Two columns with a gutter down the middle, where every source's line runs without crossing a box.
    const gutter = 28
    const w = Math.floor((width - gutter) / 2)
    sourceKeys.forEach((key, i) => {
      nodes[`source:${key}`] = { x: i % 2 ? width - w / 2 : w / 2, y: h / 2 + Math.floor(i / 2) * (h + 8), w, h }
    })
    const top = Math.max(1, Math.ceil(sourceKeys.length / 2)) * (h + 8) + 40
    STAGES.forEach((id, i) => { nodes[id] = { x: width / 2, y: top + i * 104 + h / 2, w: Math.min(220, width), h } })
    const storeW = Math.floor((width - 16) / 3)
    const storeY = top + STAGES.length * 104 + h / 2
    const gap = 8
    STORES.forEach((id, i) => { nodes[id] = { x: storeW / 2 + i * (storeW + gap), y: storeY, w: storeW, h } })
    height = storeY + h / 2
  } else {
    const w = Math.min(150, Math.floor(width / 5) - 44) // the gap has to be long enough to see traffic on
    const column = (i) => w / 2 + (i * (width - w)) / 4
    height = Math.max(360, sourceKeys.length * (h + 16))
    const spread = (n, i) => (height / n) * (i + 0.5)
    sourceKeys.forEach((key, i) => { nodes[`source:${key}`] = { x: column(0), y: spread(sourceKeys.length, i), w, h } })
    STAGES.forEach((id, i) => { nodes[id] = { x: column(i + 1), y: height / 2, w, h } })
    STORES.forEach((id, i) => { nodes[id] = { x: column(4), y: spread(STORES.length, i), w, h } })
  }

  const curve = (a, b) => {
    if (vertical) {
      const [y1, y2] = [a.y + a.h / 2, b.y - b.h / 2]
      return `M ${a.x} ${y1} C ${a.x} ${(y1 + y2) / 2} ${b.x} ${(y1 + y2) / 2} ${b.x} ${y2}`
    }
    const [x1, x2] = [a.x + a.w / 2, b.x - b.w / 2]
    return `M ${x1} ${a.y} C ${(x1 + x2) / 2} ${a.y} ${(x1 + x2) / 2} ${b.y} ${x2} ${b.y}`
  }
  // Narrow: out of the box's inner side into the gutter, then straight down.
  const feed = (a, b) => {
    const side = a.x < width / 2 ? 1 : -1
    const x = width / 2
    return `M ${a.x + (side * a.w) / 2} ${a.y} Q ${x} ${a.y} ${x} ${a.y + 18} L ${x} ${b.y - b.h / 2}`
  }
  const link = (from, to) => ({ id: `${from}>${to}`, from, to, d: (vertical && from.startsWith('source:') ? feed : curve)(nodes[from], nodes[to]) })
  const links = [
    ...sourceKeys.map((key) => link(`source:${key}`, 'cloudflare')),
    link('cloudflare', 'balancer'),
    link('balancer', 'app'),
    ...STORES.map((id) => link('app', id)),
  ]

  return { height, vertical, nodes, links }
}
