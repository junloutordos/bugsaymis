import test from 'node:test'
import assert from 'node:assert/strict'
import { SERVERS, arc, describe, pointOfCountry } from '../../resources/js/Utils/threats.js'

test('known countries have a point, unknown ones are listed but not drawn', () => {
  assert.equal(pointOfCountry('RU').length, 2)
  assert.equal(pointOfCountry('PH').length, 2)
  assert.equal(pointOfCountry('ZZ'), null)
  assert.equal(pointOfCountry(null), null)
})

test('an arc runs from the source to the target and bulges between', () => {
  const points = arc([55, 37], SERVERS, 20)
  assert.equal(points.length, 21)
  assert.deepEqual(points[0], [55, 37])
  assert.deepEqual(points.at(-1), SERVERS)
  assert.ok(points[10][0] > (55 + SERVERS[0]) / 2)
  assert.ok(points.flat().every(Number.isFinite))
})

test('every kind of event is described with what was done about it', () => {
  for (const type of ['probe', 'rate_limited', 'refused', 'code_failed', 'lockout', 'passkey_failed']) {
    const { title, action } = describe(type)
    assert.ok(title && action)
  }
})
