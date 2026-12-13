import test from 'node:test'
import assert from 'node:assert/strict'
import { filterFeed, filterPlaces, ringPositions, spreadMarkers, visibleAvatars } from '../../resources/js/Utils/liveAccessLayout.js'

const person = (id, state, at, devices = [{ device: 'desktop', module: 'Leave' }]) =>
  ({ id, state, devices: devices.map((d) => ({ last_activity: at, ...d })) })

test('avatars: active first, then most recent, rest counted', () => {
  const people = Array.from({ length: 61 }, (_, i) => person(i, i < 30 ? 'idle' : 'active', i))
  const { shown, more } = visibleAvatars(people, 3)
  assert.deepEqual(shown.map((p) => p.id), [60, 59, 58])
  assert.equal(more, 58)
  assert.deepEqual(visibleAvatars([person(1, 'idle', 99), person(2, 'active', 1)], 3).shown.map((p) => p.id), [2, 1])
})

test('ring positions are distinct and on the radius', () => {
  const points = ringPositions(3, 40)
  assert.equal(points.length, 3)
  assert.equal(new Set(points.map((p) => `${p.x.toFixed(2)},${p.y.toFixed(2)}`)).size, 3)
  for (const p of points) assert.ok(Math.abs(Math.hypot(p.x, p.y) - 40) < 0.001)
  assert.deepEqual(ringPositions(0, 40), [])
})

const places = [
  { key: 'campus', staff: 2, students: 6, parents: 0, devices: { desktop: 7, phone: 1 }, modules: { Leave: 2 },
    people: [person(1, 'active', 1), person(2, 'active', 1, [{ device: 'phone', module: 'DTR' }])] },
  { key: 'ph:surigao', staff: 1, students: 0, parents: 0, devices: { desktop: 1 }, modules: { Leave: 1 }, people: [person(3, 'active', 1)] },
]

test('no filter shows everyone', () => {
  assert.deepEqual(filterPlaces(places, {}).map((p) => p.shown), [8, 1])
})

test('device filter drops places without it and keeps counts right', () => {
  const out = filterPlaces(places, { device: 'phone' })
  assert.deepEqual(out.map((p) => [p.key, p.shown]), [['campus', 1]])
  assert.deepEqual(out[0].people.map((p) => p.id), [2])
})

test('place and module filters', () => {
  assert.deepEqual(filterPlaces(places, { placeKey: 'ph:surigao' }).map((p) => p.key), ['ph:surigao'])
  assert.deepEqual(filterPlaces(places, { module: 'Leave' }).map((p) => [p.key, p.shown]), [['campus', 2], ['ph:surigao', 1]])
})

test('a filter still counts people when none are sent', () => {
  const anonymous = places.map((p) => ({ ...p, people: [] }))
  assert.deepEqual(filterPlaces(anonymous, { device: 'desktop' }).map((p) => p.shown), [7, 1])
})

test('markers that would overlap are pushed apart, the first stays put', () => {
  const out = spreadMarkers([{ x: 100, y: 100 }, { x: 104, y: 100 }, { x: 100, y: 100 }, { x: 400, y: 300 }], 50)
  assert.deepEqual(out[0], { x: 100, y: 100 })
  assert.deepEqual(out[3], { x: 400, y: 300 })
  for (let i = 0; i < 3; i++) for (let j = i + 1; j < 3; j++) assert.ok(Math.hypot(out[i].x - out[j].x, out[i].y - out[j].y) >= 49.5)
})

test('a crowding marker is pushed the way it already lies', () => {
  const [, west] = spreadMarkers([{ x: 300, y: 300 }, { x: 292, y: 300 }], 100)
  assert.ok(west.x <= 201 && Math.abs(west.y - 300) < 1, JSON.stringify(west))
})

test('the live feed follows the same filters as the map', () => {
  const feed = [{ id: 1, place_key: 'campus', device: 'desktop', module: 'Leave' }, { id: 2, place_key: 'ph:surigao', device: 'phone', module: 'DTR' }]
  assert.deepEqual(filterFeed(feed, {}).map((r) => r.id), [1, 2])
  assert.deepEqual(filterFeed(feed, { placeKey: 'campus' }).map((r) => r.id), [1])
  assert.deepEqual(filterFeed(feed, { device: 'phone' }).map((r) => r.id), [2])
  assert.deepEqual(filterFeed(feed, { module: 'Leave' }).map((r) => r.id), [1])
})
