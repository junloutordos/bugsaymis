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
  const lines = readFileSync(file, 'utf8').split('\n')
  lines.forEach((line, i) => {
    if (line.includes('theme-ok') || lines[i - 1]?.includes('theme-ok')) return
    for (const m of line.matchAll(HEX)) {
      if (new RegExp(`night:(?:[a-z-]+:)*${m[2]}-`).test(line)) continue
      console.log(`${file}:${i + 1}: ${m[0]}`)
      hits++
    }
  })
}
if (hits) {
  console.error(`${hits} fixed colour(s) without a dark partner.`)
  process.exit(1)
}
console.log('check:theme ok')
