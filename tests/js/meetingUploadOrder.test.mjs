import test from 'node:test'
import assert from 'node:assert/strict'
import { detectRecordedAt, buildEntries, moveEntry, toManifest, toLocalInput, fromLocalInput } from '../../resources/js/Composables/meetings/uploadOrder.js'

const f = (name, lastModified, size = 10) => ({ name, lastModified, size })

test('Zoom cloud names are GMT (UTC)', () => {
  const r = detectRecordedAt('GMT20261001-013000_Recording_1280x720.mp4', 0)
  assert.equal(r.source, 'filename')
  assert.equal(r.at.toISOString(), '2026-10-01T01:30:00.000Z')
})

test('local Zoom folder style and compact style are read as local time', () => {
  const a = detectRecordedAt('2026-10-01 09.30.00 Faculty meeting.m4a', 0)
  const b = detectRecordedAt('REC_20261001_093000.wav', 0)
  assert.equal(a.source, 'filename')
  assert.equal(a.at.getTime(), new Date(2026, 9, 1, 9, 30, 0).getTime())
  assert.equal(b.at.getTime(), new Date(2026, 9, 1, 9, 30, 0).getTime())
})

test('impossible dates fall back to lastModified', () => {
  const r = detectRecordedAt('20261301_256099.mp3', 1_700_000_000_000)
  assert.equal(r.source, 'modified')
  assert.equal(r.at.getTime(), 1_700_000_000_000)
})

test('entries are sorted by detected time regardless of pick order', () => {
  const entries = buildEntries([
    f('later.mp3', Date.UTC(2026, 9, 1, 5)),
    f('GMT20261001-010000_Recording.mp4', 0),
    f('middle.mp3', Date.UTC(2026, 9, 1, 3)),
  ])
  assert.deepEqual(entries.map((e) => e.name), ['GMT20261001-010000_Recording.mp4', 'middle.mp3', 'later.mp3'])
})

test('ties are broken by natural name order, not pick order', () => {
  const t = Date.UTC(2026, 9, 1, 3)
  const entries = buildEntries([f('part10.mp3', t), f('part2.mp3', t), f('part1.mp3', t)])
  assert.deepEqual(entries.map((e) => e.name), ['part1.mp3', 'part2.mp3', 'part10.mp3'])
})

test('moveEntry reorders without mutating the input, toManifest emits ISO UTC', () => {
  const entries = buildEntries([f('a.mp3', Date.UTC(2026, 9, 1, 1)), f('b.mp3', Date.UTC(2026, 9, 1, 2))])
  const moved = moveEntry(entries, 1, 0)
  assert.deepEqual(moved.map((e) => e.name), ['b.mp3', 'a.mp3'])
  assert.deepEqual(entries.map((e) => e.name), ['a.mp3', 'b.mp3'])
  assert.deepEqual(toManifest(entries)[0], { name: 'a.mp3', size: 10, recorded_at: '2026-10-01T01:00:00.000Z' })
})

test('datetime-local round trip', () => {
  const d = new Date(2026, 9, 1, 9, 5, 0)
  assert.equal(toLocalInput(d), '2026-10-01T09:05')
  assert.equal(fromLocalInput('2026-10-01T09:05').getTime(), d.getTime())
})
