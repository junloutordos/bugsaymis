import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url))
const text = (path) => read(path).toString('utf8')
const manifest = () => JSON.parse(text('public/manifest.json'))

test('manifest describes a standalone Atlas app', () => {
  const m = manifest()
  assert.equal(m.name, 'Atlas')
  assert.equal(m.short_name, 'Atlas')
  assert.equal(m.id, '/dashboard')
  assert.equal(m.start_url, '/dashboard')
  assert.equal(m.scope, '/')
  assert.equal(m.display, 'standalone')
  assert.equal(m.theme_color, '#0088F0')
  assert.equal(m.background_color, '#FFFFFF')
})

test('every icon exists at its declared size', () => {
  const icons = manifest().icons
  assert.deepEqual(
    icons.map((i) => `${i.purpose} ${i.sizes}`).sort(),
    ['any 192x192', 'any 512x512', 'maskable 192x192', 'maskable 512x512'],
  )
  for (const icon of icons) {
    assert.match(icon.src, /\?v=1$/)
    const png = read(`public${icon.src.replace(/\?v=1$/, '')}`)
    assert.equal(`${png.readUInt32BE(16)}x${png.readUInt32BE(20)}`, icon.sizes, icon.src)
  }
})

test('page shell links the manifest with Atlas blue, except on the student portal and queue tickets', () => {
  const blade = text('resources/views/app.blade.php')
  assert.ok(blade.includes('<meta name="theme-color" content="#0088F0">'))
  assert.match(
    blade,
    /@unless\(request\(\)->is\('student-portal', 'student-portal\/\*', 'requests\/queue\/\*'\)\)\s*<link rel="manifest" href="\/manifest\.json">\s*@endunless/,
  )
  assert.ok(blade.includes('apple-touch-icon.png?v=3'))
  assert.ok(!blade.includes('#0A2A5E'))
})

test('push worker is never long-cached', () => {
  assert.ok(text('docker/nginx-app.conf').includes('location ~* ^/(sw|crcmis-sw|atlas-sw)\\.js$'))
})

test('no service worker caches pages', () => {
  assert.doesNotMatch(text('public/atlas-sw.js'), /addEventListener\(\s*['"]fetch['"]/)
})
