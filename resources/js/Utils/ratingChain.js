/** Turns the flat rating-chain nodes into a tree under the Campus Director. */
export function buildTree(nodes) {
  const byKey = new Map((nodes ?? []).map((n) => [n.key, { ...n, children: [] }]))
  const root = byKey.get('campus_director')
  if (!root) return null

  for (const node of byKey.values()) {
    if (node !== root) (byKey.get(node.parent_key) ?? root).children.push(node)
  }
  for (const node of byKey.values()) {
    node.children.sort((a, b) => a.title.localeCompare(b.title))
  }

  return root
}

const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`

/** Health-check lines: what needs attention, then what is fine. */
export function healthItems(health) {
  if (!health) return []

  const checks = [
    { list: health.no_rater, ok: null, text: () => 'Some rows would have no rater' },
    { list: health.stranded_rows, ok: null, text: (n) => `${plural(n, 'submitted row', 'submitted rows')} with no active rater` },
    { list: health.loops, ok: 'No circular chains', text: (n) => plural(n, 'circular chain', 'circular chains') },
    { list: health.vacant, ok: 'Every rater position has a holder', text: (n) => `${plural(n, 'position', 'positions')} without a holder` },
    { list: health.two_holders, ok: null, text: (n) => `${plural(n, 'position', 'positions')} with more than one holder` },
    { list: health.no_rule, ok: 'Every held position has a rule', text: (n) => `${plural(n, 'position', 'positions')} without a rule` },
    { list: health.self_escalations, ok: null, text: (n) => `${plural(n, 'holder', 'holders')} also in the rating position: passes up the chain` },
  ]

  const items = checks.flatMap(({ list, ok, text }) => {
    if (list?.length) return [{ level: 'warn', text: text(list.length), details: list }]
    return ok ? [{ level: 'ok', text: ok, details: [] }] : []
  })

  if (health.unmapped_plans) {
    const n = health.unmapped_plans
    items.push({ level: 'warn', text: `${plural(n, 'work plan still uses', 'work plans still use')} the old "Rated By" text`, details: [] })
  }

  return items.sort((a, b) => (a.level === b.level ? 0 : a.level === 'warn' ? -1 : 1))
}

export const RATER_TYPES = [
  { value: 'supervisor', label: 'Primary supervisor' },
  { value: 'designation', label: 'Holder of a designation' },
  { value: 'role', label: 'Holder of a system role' },
  { value: 'academic_unit_head', label: "The ratee's Academic Unit Head" },
  { value: 'committee_chair', label: "The committee's chair" },
  { value: 'campus_director', label: 'Campus Director' },
  { value: 'user', label: 'A named person' },
]

export const needsReference = (raterType) => ['designation', 'role', 'user'].includes(raterType)
