// Guard: lists must paginate with <PaginationControl>, not hand-built Prev/Next buttons.
// Flags a .vue file that renders a "Prev"/"Previous" button but has no <PaginationControl>.
// Legit non-list navigation (e.g. week pickers) lives in scripts/pagination-baseline.json.
import { readFileSync, readdirSync, statSync, existsSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const walk = (d) => readdirSync(d).flatMap((n) => {
  const p = join(d, n)
  return statSync(p).isDirectory() ? walk(p) : p.endsWith('.vue') ? [p] : []
})
const found = walk('resources/js').filter((f) => {
  if (f.endsWith('PaginationControl.vue')) return false
  const s = readFileSync(f, 'utf8')
  return />\s*(?:<[^>]+>\s*)*(Prev|Previous)\s*<\//.test(s) && !s.includes('<PaginationControl')
})

const basePath = 'scripts/pagination-baseline.json'
if (process.argv.includes('--update')) {
  writeFileSync(basePath, JSON.stringify(found, null, 2) + '\n')
  console.log('check-pagination: baseline updated')
  process.exit(0)
}
const base = existsSync(basePath) ? JSON.parse(readFileSync(basePath, 'utf8')) : []
const bad = found.filter((f) => !base.includes(f))
if (bad.length) {
  console.error('check-pagination: hand-built Prev/Next found. Use <PaginationControl> instead:')
  bad.forEach((f) => console.error('  ' + f))
  process.exit(1)
}
console.log(`check-pagination: OK (${base.length} known non-list exceptions in baseline)`)
