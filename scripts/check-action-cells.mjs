// Guard: table action cells must use <AppActionCell> + <AppIconButton>, not text links/buttons.
// Flags a <td> whose only content is a text-labelled action (View / Edit / Delete ...).
// Existing leftovers live in scripts/action-cells-baseline.json; new ones fail the check.
import { readFileSync, readdirSync, statSync, existsSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const VERBS = '(View|Edit|Open|Review|Manage|Print|Approve|Reject|Decline|Delete|Remove|Download|Cancel|Details|Archive|Restore|Send|Return)'
const CELL = /<td\b[^>]*>((?:(?!<\/td>)[\s\S])*?)<\/td>/g
const ACTION = new RegExp(`^\\s*<(?:Link|a|button|AppButton)\\b[^>]*>\\s*(?:<[A-Za-z]+Icon[^>]*/>\\s*)?${VERBS}\\b[^<{]{0,20}</(?:Link|a|button|AppButton)>\\s*$`)

const walk = (d) => readdirSync(d).flatMap((n) => {
  const p = join(d, n)
  return statSync(p).isDirectory() ? walk(p) : p.endsWith('.vue') ? [p] : []
})

const found = {}
for (const f of walk('resources/js')) {
  const s = readFileSync(f, 'utf8')
  let n = 0
  for (const m of s.matchAll(CELL)) if (ACTION.test(m[1])) n++
  if (n) found[f] = n
}

const basePath = 'scripts/action-cells-baseline.json'
if (process.argv.includes('--update')) {
  writeFileSync(basePath, JSON.stringify(found, null, 2) + '\n')
  console.log('check-action-cells: baseline updated')
  process.exit(0)
}
const base = existsSync(basePath) ? JSON.parse(readFileSync(basePath, 'utf8')) : {}
const bad = Object.entries(found).filter(([f, n]) => n > (base[f] ?? 0))
if (bad.length) {
  console.error('check-action-cells: text-only action cells found. Use <AppActionCell><AppIconButton intent="view" .../></AppActionCell>:')
  bad.forEach(([f, n]) => console.error(`  ${f} (${n})`))
  process.exit(1)
}
console.log(`check-action-cells: OK (${Object.values(base).reduce((a, b) => a + b, 0)} known leftovers in baseline)`)
