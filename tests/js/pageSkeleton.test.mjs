import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { isPageChange } from '../../resources/js/Composables/pageSkeleton.js'

const layout = readFileSync(new URL('../../resources/js/Layouts/AdminLayout.vue', import.meta.url), 'utf8')

test('moving to another page shows the skeleton', () => {
  assert.equal(isPageChange({ method: 'get', async: false }), true)
})

test('a timed background reload keeps the page on screen', () => {
  assert.equal(isPageChange({ method: 'get', async: true }), false)
})

test('a save keeps the page on screen', () => {
  assert.equal(isPageChange({ method: 'post', async: false }), false)
})

test('the layout shows the skeleton only for a page change', () => {
  assert.match(layout, /if \(isPageChange\(event\.detail\.visit\)\) \{/)
})

test('a background reload finishing does not end a page change', () => {
  assert.match(layout, /if \(event\.detail\.visit\.async\) return;/)
})
