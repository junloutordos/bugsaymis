#!/usr/bin/env node
/**
 * Guard: destructive actions must ask before they fire.
 *
 * Flags, in resources/js/**\/*.vue:
 *   1. `.delete(...)` calls (router / axios / useForm) with no confirm in the same function.
 *   2. Native `confirm()` / `window.confirm()` / `window.prompt()` — use Composables/useConfirm.js instead.
 *
 * A "confirm" is confirmDelete / confirmAction / confirmThen / Swal.fire / a confirm modal / a PIN request
 * appearing in the ~25 lines above the call (back to the nearest function boundary).
 *
 * Existing, reviewed exceptions live in scripts/check-confirms.baseline.json (keyed by file + route, so line
 * moves don't matter). New code that trips the check should add a real confirm — or, if the action is already
 * gated by a modal/reason form, put `// confirm-ok: <why>` on the line above or on the call line.
 *
 *   node scripts/check-confirms.mjs                  check (exit 1 on new violations)
 *   node scripts/check-confirms.mjs --update-baseline  accept the current findings as the baseline
 */
import { readFileSync, writeFileSync, existsSync, readdirSync, statSync } from 'node:fs'
import { join, relative, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..')
const JS = join(ROOT, 'resources/js')
const BASELINE = join(ROOT, 'scripts/check-confirms.baseline.json')

const DELETE_CALL = /\b(?:[A-Za-z_$][\w$]*)\.delete\(/
const NATIVE = /(?:^|[^\w.$])(?:window\.)?(confirm|prompt)\(|window\.(?:confirm|prompt)\(/
const CONFIRMED = /confirmDelete|confirmAction|confirmThen|promptReason|Swal\.fire|ConfirmModal|requestPin|confirmPin|showPinModal/
const OK_MARK = /confirm-ok/

function walk(dir, out = []) {
  for (const name of readdirSync(dir)) {
    const p = join(dir, name)
    if (statSync(p).isDirectory()) walk(p, out)
    else if (name.endsWith('.vue')) out.push(p)
  }
  return out
}

// Only the <script> block: `.delete(` in a template or comment is not a call we gate here.
function scriptRange(lines) {
  let start = lines.findIndex((l) => /^<script\b/.test(l))
  let end = lines.findIndex((l, i) => i > start && /^<\/script>/.test(l))
  return start < 0 ? [0, -1] : [start + 1, end < 0 ? lines.length : end]
}

function routeOf(lines, i) {
  const ctx = lines.slice(i, i + 3).join(' ')
  const m = ctx.match(/route\(\s*['"]([^'"]+)['"]/) || ctx.match(/['"`](\/[^'"`]+)['"`]/)
  return m ? m[1] : ctx.trim().slice(0, 60)
}

function scopeAbove(lines, i, from) {
  const window = lines.slice(Math.max(from, i - 25), i + 1)
  // trim to the nearest function boundary so a neighbour's confirm doesn't count
  let cut = 0
  window.forEach((l, idx) => { if (idx < window.length - 1 && !/\.then\(/.test(l) && /\bfunction\b|=>\s*\{\s*$|=>\s*$|\basync\s*\(/.test(l)) cut = idx })
  return window.slice(cut).join('\n')
}

// HTTP deletes only: the argument is route(...) or a URL string/template — not Set/Map/URLSearchParams.delete.
function isHttpDelete(lines, i) {
  const line = lines[i]
  if (!DELETE_CALL.test(line)) return false
  const arg = line.slice(line.indexOf('.delete(') + '.delete('.length).trim() || (lines[i + 1] ?? '').trim()
  return /^(route\(|['"`]\/|`)/.test(arg)
}

function scan() {
  const found = []
  for (const file of walk(JS)) {
    const rel = relative(JS, file)
    const lines = readFileSync(file, 'utf8').split('\n')
    const [from, to] = scriptRange(lines)
    for (let i = from; i < to; i++) {
      const line = lines[i]
      if (/^\s*(\/\/|\*)/.test(line)) continue
      if (OK_MARK.test(line) || OK_MARK.test(lines[i - 1] ?? '')) continue

      if (NATIVE.test(line) && !/\bconfirm\s*\(\s*(pin|position)\b/.test(line) && !/^\s*(async\s+)?function\s+confirm\b/.test(line)
          && !/^\s*confirm\s*\(\s*\)\s*\{/.test(line)) {
        found.push({ file: rel, line: i + 1, kind: 'native-dialog', key: `${rel}::native::${line.trim().slice(0, 70)}` })
      }
      if (isHttpDelete(lines, i)) {
        if (!CONFIRMED.test(scopeAbove(lines, i, from))) {
          found.push({ file: rel, line: i + 1, kind: 'delete-without-confirm', key: `${rel}::delete::${routeOf(lines, i)}` })
        }
      }
    }
  }
  return found
}

const found = scan()

if (process.argv.includes('--update-baseline')) {
  const keys = [...new Set(found.map((f) => f.key))].sort()
  writeFileSync(BASELINE, JSON.stringify(keys, null, 2) + '\n')
  console.log(`Baseline written: ${keys.length} reviewed exceptions.`)
  process.exit(0)
}

const baseline = new Set(existsSync(BASELINE) ? JSON.parse(readFileSync(BASELINE, 'utf8')) : [])
const fresh = found.filter((f) => !baseline.has(f.key))

if (fresh.length === 0) {
  console.log(`check-confirms: OK (${found.length} known exceptions in baseline).`)
  process.exit(0)
}

console.error(`check-confirms: ${fresh.length} action(s) without a confirmation:\n`)
for (const f of fresh) {
  const hint = f.kind === 'native-dialog'
    ? 'native browser dialog — use confirmDelete()/confirmAction() from @/Composables/useConfirm.js'
    : 'delete with no confirm — wrap in confirmDelete(), or add `// confirm-ok: <why>` if a modal/reason form already gates it'
  console.error(`  resources/js/${f.file}:${f.line}  ${hint}`)
}
process.exit(1)
