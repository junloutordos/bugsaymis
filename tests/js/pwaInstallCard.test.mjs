import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const card = readFileSync(new URL('../../resources/js/Components/Layout/InstallAppCard.vue', import.meta.url), 'utf8')

test('card sits in the bottom-right corner (the floating Dyna button is phones only)', () => {
  assert.match(card, /fixed bottom-4 right-4 /)
})

test('card can be closed with an X that snoozes like "Not now"', () => {
  assert.match(card, /aria-label="Dismiss"[^>]*@click="notNow"/)
})
