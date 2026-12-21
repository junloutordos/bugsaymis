import test from 'node:test'
import { readFileSync } from 'node:fs'
import assert from 'node:assert/strict'
import postcss from 'postcss'
import tailwindcss from 'tailwindcss'
import colors from 'tailwindcss/colors.js'
import config from '../../tailwind.config.js'
import { buildTheme, LIGHT_NEUTRAL } from '../../tailwind.theme.js'

const theme = buildTheme(config.theme.extend.colors)
const rgb = (hex) => { let h = hex.slice(1); if (h.length === 3) h = [...h].map((c) => c + c).join(''); return [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16)).join(' ') }
const lum = (s) => s.split(' ').map(Number).map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }).reduce((a, v, i) => a + v * [0.2126, 0.7152, 0.0722][i], 0)
const contrast = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((m, n) => n - m); return (x + 0.05) / (y + 0.05) }
const CARD = '24 25 28'

const compile = async (raw) => (await postcss([tailwindcss({ ...config, content: [{ raw, extension: 'html' }] })])
  .process('@tailwind base; @tailwind utilities;', { from: undefined })).css
const rule = (css, selector) => css.slice(css.indexOf(selector), css.indexOf('}', css.indexOf(selector)))

test('light values equal the original hex, except the tinted neutrals', () => {
  const custom = config.theme.extend.colors
  assert.ok(Object.keys(theme.light).length > 500)
  for (const [name, value] of Object.entries(theme.light)) {
    if (name === '--bg-white') { assert.equal(value, '255 255 255'); continue }
    if (name === '--bg-canvas') { assert.equal(value, rgb('#F4F8FC')); continue }
    const [, kind, family, shade] = name.match(/^--(bg|tx|bd)-([a-z]+)-(\d+)$/)
    // Light neutrals are deliberately tinted toward the brand navy.
    const tint = ['slate', 'gray'].includes(family) && LIGHT_NEUTRAL[kind][shade]
    assert.equal(value, rgb(tint || (custom[family]?.[shade] ?? colors[family][shade])), name)
  }
})

test('text is readable on the card', () => {
  for (const s of [400, 500, 600, 700, 800, 900]) assert.ok(contrast(theme.dark[`--tx-slate-${s}`], CARD) >= 4.5, `slate-${s}`)
  for (const f of ['indigo', 'success', 'warning', 'danger']) {
    assert.ok(contrast(theme.dark[`--tx-${f}-700`], CARD) >= 4.5, `${f}-700 on card`)
    assert.ok(contrast(theme.dark[`--tx-${f}-700`], theme.dark[`--bg-${f}-50`]) >= 4.5, `${f}-700 on tint`)
  }
})

test('faint white stays white, solid white follows the card', async () => {
  const css = await compile('<i class="bg-white bg-white/10 bg-white/95"></i>')
  assert.match(rule(css, '.bg-white\\/10 '), /255 255 255|#fff/)
  assert.doesNotMatch(rule(css, '.bg-white\\/10 '), /--bg-white/)
  assert.match(rule(css, '.bg-white\\/95 '), /var\(--bg-white\)/)
  assert.match(rule(css, '.bg-white '), /var\(--bg-white\)/)
})

test('dark values are screen only and theme-light resets them', async () => {
  const css = await compile('<i class="bg-white"></i>')
  const root = postcss.parse(css)
  let found = 0
  root.walkRules((r) => {
    if (!r.selector.includes('.dark')) return
    found++
    assert.equal(r.parent.type, 'atrule')
    assert.equal(r.parent.params, 'screen')
  })
  assert.ok(found > 0, 'no dark block')
  assert.match(css, /:root,\s*\.theme-light\s*\{[^}]*--bg-white: 255 255 255/)
})

test('night variant leaves dark: alone', async () => {
  const css = await compile('<i class="dark:bg-black night:hidden"></i>')
  assert.match(css, /@media \(prefers-color-scheme: dark\)\s*\{\s*\.dark\\:bg-black/)
  assert.match(css, /@media screen\s*\{[^@]*:root\.dark \.night\\:hidden/)
})

test('a border with no colour class follows the theme', async () => {
  // Preflight gives every element this colour, so `border` and `divide-y` alone rely on it.
  const css = await compile('<i class="border"></i>')
  assert.match(css, /border-color: rgb\(var\(--bd-gray-200\)\)/)
  assert.doesNotMatch(css, /border-color: #e5e7eb/)
})

test('theme-light changes nothing while the page is already light', () => {
  postcss.parse(readFileSync('resources/css/app.css', 'utf8')).walkRules((r) => {
    if (r.selector.includes('.theme-light') && r.nodes.some((n) => n.prop === 'color')) assert.match(r.selector, /:root\.dark/, r.selector)
  })
})

test('text on surfaces that are dark in both themes keeps light ink', () => {
  for (const file of ['Pages/Hazard/Report.vue', 'Components/Access/MatrixTab.vue', 'Pages/HomeroomAttendance/AdmissionSlips/components/EditSlipSlideOver.vue']) {
    const lines = readFileSync(`resources/js/${file}`, 'utf8').split('\n')
    const dim = lines.filter((l) => /rows\.length|@click="discard"|emit\('close'\)"|Correct Class Admission Slip/.test(l) && /text-slate-300/.test(l))
    assert.deepEqual(dim, [], file)
  }
})
