import test from 'node:test'
import assert from 'node:assert/strict'
import { AREA_RADIUS_M, TILE_MIN_ZOOM, pointFor, provinceFill, zoomForPlace } from '../../resources/js/Utils/liveAccessMap.js'

const campus = { lat: 8.97612, lon: 125.59924 }

test('the campus place is drawn at the campus point, others where they were reported', () => {
  assert.deepEqual(pointFor({ campus: true, lat: 8.9, lon: 125.6 }, campus), [8.97612, 125.59924])
  assert.deepEqual(pointFor({ campus: false, lat: 9.8, lon: 125.5 }, campus), [9.8, 125.5])
  assert.deepEqual(pointFor({ campus: true, lat: 8.9, lon: 125.6 }, null), [8.9, 125.6])
})

test('provinces fade from solid to outline as streets appear', () => {
  assert.equal(provinceFill(6), 1)
  assert.equal(provinceFill(TILE_MIN_ZOOM - 0.5), 1)
  assert.equal(provinceFill(11), 0)
  assert.ok(provinceFill(9.5) > 0 && provinceFill(9.5) < 1)
})

test('flying to a place goes to street level on campus and only to the town elsewhere', () => {
  assert.equal(zoomForPlace({ campus: true }), 17)
  assert.equal(zoomForPlace({ campus: false }), 12)
  assert.equal(AREA_RADIUS_M, 10000)
})
