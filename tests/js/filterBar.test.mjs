import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const bar = readFileSync(new URL('../../resources/js/Components/AppFilterBar.vue', import.meta.url), 'utf8')

test('the search box is drawn on desktop as well as on phones', () => {
  assert.equal(bar.match(/<slot name="search"/g).length, 2)
  assert.match(bar, /hidden [^"]*sm:block[^"]*">\s*<slot name="search"/)
})
