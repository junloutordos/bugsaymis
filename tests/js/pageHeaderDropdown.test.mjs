import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

/*
 * SWR-2026-0088: the ALP "Reports" menu opened inside the hero header card and was cut off, because the card clipped
 * everything that overflowed it. The card itself must never clip: a menu in the actions slot has to be able to hang
 * below it. The cover image and the accent bar round their own corners instead.
 */
const src = readFileSync(new URL('../../resources/js/Components/AppPageHeader.vue', import.meta.url).pathname, 'utf8')
const classOf = (needle) => src.split('\n').find((line) => line.includes(needle)) ?? ''

test('the hero card does not clip its content', () => {
  const root = classOf("hero ? 'relative mb-6")
  assert.ok(root, 'hero root line not found')
  assert.doesNotMatch(root, /overflow-hidden/, 'the hero card must not use overflow-hidden')
})

test('the cover image and the accent bar still round the card corners themselves', () => {
  assert.match(classOf('$slots.cover'), /overflow-hidden rounded-t-xl/)
  assert.match(classOf('bg-gradient-to-r'), /rounded-t-xl/)
})
