import test from 'node:test'
import assert from 'node:assert/strict'
import { PART_BYTES, planParts, isTransient, uploadParts } from '../../resources/js/Composables/meetings/uploadParts.js'

test('planParts slices every file and numbers seq globally in file order', () => {
  const parts = planParts([PART_BYTES + 5, 10])
  assert.deepEqual(parts, [
    { fileIndex: 0, seq: 0, start: 0, end: PART_BYTES },
    { fileIndex: 0, seq: 1, start: PART_BYTES, end: PART_BYTES + 5 },
    { fileIndex: 1, seq: 2, start: 0, end: 10 },
  ])
})

test('isTransient classifies axios errors', () => {
  assert.equal(isTransient({}), true)
  assert.equal(isTransient({ response: { status: 503 } }), true)
  assert.equal(isTransient({ response: { status: 429 } }), true)
  assert.equal(isTransient({ response: { status: 422 } }), false)
  assert.equal(isTransient({ response: { status: 409 } }), false)
})

const opts = (over) => ({ sleep: async () => {}, now: () => 0, minIntervalMs: 0, ...over })

test('sends parts strictly in order and reports progress', async () => {
  const sent = []
  const progress = []
  await uploadParts(opts({
    parts: [{ seq: 0 }, { seq: 1 }, { seq: 2 }],
    send: async (p) => { sent.push(p.seq) },
    onProgress: (p) => progress.push(p.done),
  }))
  assert.deepEqual(sent, [0, 1, 2])
  assert.deepEqual(progress, [1, 2, 3])
})

test('retries transient failures then succeeds', async () => {
  let fails = 2
  const sent = []
  await uploadParts(opts({ parts: [{ seq: 0 }], send: async (p) => { if (fails-- > 0) throw { response: { status: 503 } }; sent.push(p.seq) } }))
  assert.deepEqual(sent, [0])
})

test('gives up after the retry budget and throws the last error', async () => {
  await assert.rejects(uploadParts(opts({ parts: [{ seq: 0 }], retryDelays: [1, 1], send: async () => { throw { response: { status: 503 } } } })), (e) => e.response.status === 503)
})

test('permanent errors are not retried', async () => {
  let calls = 0
  await assert.rejects(uploadParts(opts({ parts: [{ seq: 0 }], send: async () => { calls++; throw { response: { status: 422 } } } })))
  assert.equal(calls, 1)
})

test('paces requests to the minimum interval', async () => {
  let t = 0
  const waits = []
  await uploadParts({ parts: [{ seq: 0 }, { seq: 1 }], send: async () => { t += 100 }, now: () => t, sleep: async (ms) => { waits.push(ms); t += ms }, minIntervalMs: 1600 })
  assert.deepEqual(waits, [1500])   // one wait between the two parts, none after the last
})
