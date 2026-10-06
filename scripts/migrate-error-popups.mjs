// Rewrites failure popups `Swal.fire('Error', …)` to the unified error panel (showError).
// Dry-run by default:  node scripts/migrate-error-popups.mjs [--write] [--dir resources/js/Pages/X]
// Only two exact patterns are rewritten; every other 'Error' popup is reported as manual.
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const CATCH = /Swal\.fire\('Error',\s*(err|e|error)\.response\?\.data\?\.message\s*(?:\?\?|\|\|)\s*'((?:[^'\\]|\\.)*)',\s*'error'\)/g
const BAG = /Swal\.fire\('Error',\s*Object\.values\((e|errors|err)\)\[0\],\s*'error'\)/g
const ANY_ERROR_POPUP = /Swal\.fire\('Error'/g

const IMPORT_LINE = "import { useErrorHandler } from '@/Composables/useErrorHandler'"
const COMPOSABLE_LINE = 'const { showError } = useErrorHandler()'

const lineOf = (src, index) => src.slice(0, index).split('\n').length

export function migrateSource(source) {
  if (!ANY_ERROR_POPUP.test(source)) { ANY_ERROR_POPUP.lastIndex = 0; return { output: source, changes: 0, manual: [] } }
  ANY_ERROR_POPUP.lastIndex = 0

  const canRewrite = /<script\s+setup[^>]*>/.test(source) && !/\bshowError\b/.test(source)
  let output = source
  let changes = 0

  if (canRewrite) {
    output = output.replace(CATCH, (_m, v, fb) => { changes++; return `showError(${v}, { fallback: '${fb}' })` })
    output = output.replace(BAG, (_m, v) => { changes++; return `showError({ errors: ${v} })` })
  }

  // Anything still calling the 'Error' popup (or everything, when the file cannot be rewritten) is manual.
  const manual = []
  for (const m of output.matchAll(ANY_ERROR_POPUP)) {
    manual.push(`line ${lineOf(output, m.index)}${canRewrite ? '' : ' (file not rewritable: no <script setup> or name clash)'}`)
  }

  if (changes === 0) return { output: source, changes: 0, manual }

  // Inject the import + composable after the last top-level import of <script setup>.
  const open = output.match(/<script\s+setup[^>]*>/)
  const start = open.index + open[0].length
  const end = output.indexOf('</script>', start)
  const lines = output.slice(start, end).split('\n')
  let lastImportEnd = -1
  for (let i = 0; i < lines.length; i++) {
    if (/^import\s/.test(lines[i])) {
      let j = i
      while (j < lines.length && !/from\s+['"][^'"]+['"]|^import\s+['"]/.test(lines[j])) j++
      lastImportEnd = j
      i = j
    }
  }
  const insertAt = lastImportEnd + 1
  const add = []
  if (!source.includes('useErrorHandler')) add.push(IMPORT_LINE)
  lines.splice(insertAt, 0, ...add)
  // composable line goes after the import block, separated by a blank line
  const afterImports = insertAt + add.length
  lines.splice(afterImports, 0, '', COMPOSABLE_LINE)
  let script = lines.join('\n')

  // Drop the Swal import only when nothing else uses Swal.
  const swalImport = /^import\s+Swal\s+from\s+['"]sweetalert2['"]\s*;?\n/m
  const rest = script.replace(swalImport, '')
  if (!/\bSwal\b/.test(rest)) script = rest

  output = output.slice(0, start) + script + output.slice(end)
  return { output, changes, manual }
}

function walk(dir, out = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name)
    if (entry.isDirectory()) walk(full, out)
    else if (/\.(vue|js)$/.test(entry.name)) out.push(full)
  }
  return out
}

const SKIP = [/Components\/Errors\//, /Pages\/Errors\//, /Composables\/useErrorHandler\.js$/, /Utils\/errors\//]

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const args = process.argv.slice(2)
  const write = args.includes('--write')
  const dirIdx = args.indexOf('--dir')
  const root = dirIdx >= 0 ? args[dirIdx + 1] : 'resources/js'
  let total = 0
  let manualTotal = 0
  for (const file of walk(root)) {
    if (SKIP.some((re) => re.test(file))) continue
    const src = fs.readFileSync(file, 'utf8')
    const { output, changes, manual } = migrateSource(src)
    if (!changes && !manual.length) continue
    total += changes
    manualTotal += manual.length
    console.log(`${write ? 'wrote' : 'would change'} ${file}: ${changes} change(s)`)
    for (const m of manual) console.log(`  manual: ${m}`)
    if (write && changes) fs.writeFileSync(file, output)
  }
  console.log(`\n${total} change(s), ${manualTotal} manual site(s)${write ? '' : ' (dry run)'}`)
}
