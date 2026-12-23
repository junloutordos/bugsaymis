import assert from 'node:assert/strict'
import { readFileSync, readdirSync } from 'node:fs'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('../../resources/js/', import.meta.url))

// The build ships Vue without the template compiler, so a `template:` string renders nothing.
test('no component is written as a template string', () => {
  const offenders = readdirSync(root, { recursive: true })
    .filter((file) => /\.(vue|js)$/.test(file))
    .filter((file) => /^\s*template:\s*[`'"]/m.test(readFileSync(root + file, 'utf8')))
  assert.deepEqual(offenders, [])
})
