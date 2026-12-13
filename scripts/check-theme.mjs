// Fails when a staff screen hardcodes a colour that the dark theme cannot change.
// A fixed hex needs a `night:` partner in the same class string, or a "theme-ok" comment on the line or above it.
import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'

const excluded = [...readFileSync('config/appearance.php', 'utf8').split("'excluded' => [")[1].split('],')[0]
  .matchAll(/'([^']+)'/g)].map((m) => new RegExp(m[1]))

const walk = (dir) => readdirSync(dir, { withFileTypes: true })
  .flatMap((e) => (e.isDirectory() ? walk(join(dir, e.name)) : [join(dir, e.name)]))

const HEX = /(?<![\w:-])((?:(?!night:)[a-z-]+:)*)(bg|text|border|from|via|to)(?:-[trblxy])?-\[#[0-9a-fA-F]{3,8}\]/g
let hits = 0
for (const file of walk('resources/js').filter((f) => f.endsWith('.vue'))) {
  const page = file.replace(/^resources\/js\/(Pages\/)?/, '').replace(/\.vue$/, '')
  if (excluded.some((re) => re.test(page))) continue
  const text = readFileSync(file, 'utf8')
  const lines = text.split('\n')
  // Signature ink is dark and see-through, so the picture needs a light backing on itself or close above.
  for (const m of text.matchAll(/<img\b(?:[^>"]|"[^"]*")*>/g)) {
    if (!/signature/i.test(m[0])) continue
    const line = text.slice(0, m.index).split('\n').length
    if ([m[0], ...lines.slice(Math.max(0, line - 4), line)].some((l) => l.includes('theme-light'))) continue
    console.log(`${file}:${line}: signature image without theme-light`)
    hits++
  }
  lines.forEach((line, i) => {
    const bright = /(?<![\w-])bg-(amber|yellow|lime)-(300|400)(?![\w/])/.test(line) && /(?<![\w:-])text-(slate|amber|yellow|lime)-(800|900)/.test(line)
    // View-as sessions are always light.
    if (bright && !file.endsWith('ImpersonationBanner.vue')) {
      console.log(`${file}:${i + 1}: dark ink on a bright fill turns light in dark`)
      hits++
    }
    if (line.includes('theme-ok') || lines[i - 1]?.includes('theme-ok')) return
    for (const m of line.matchAll(HEX)) {
      if (new RegExp(`night:(?:[a-z-]+:)*${m[2]}-`).test(line)) continue
      console.log(`${file}:${i + 1}: ${m[0]}`)
      hits++
    }
  })
}
if (hits) {
  console.error(`${hits} colour problem(s) for the dark theme.`)
  process.exit(1)
}
console.log('check:theme ok')
