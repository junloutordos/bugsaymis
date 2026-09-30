import test from 'node:test'
import assert from 'node:assert/strict'
import { createChunkQueue } from '../../resources/js/Composables/meetings/meetingChunkQueue.js'

const memoryStore = () => {
  const m = new Map()
  return {
    m,
    put: async (i) => { m.set(i.key, i) },
    remove: async (k) => { m.delete(k) },
    list: async () => [...m.values()],
  }
}
const item = (seq) => ({ key: `1:${seq}`, meetingId: 1, seq, blob: `b${seq}`, durationMs: 30000 })
const noSleep = async () => {}

test('uploads in seq order and clears the store', async () => {
  const store = memoryStore()
  const sent = []
  const q = createChunkQueue({ store, sleep: noSleep, upload: async (i) => { sent.push(i.seq) } })
  q.push(item(0)); q.push(item(1)); q.push(item(2))
  await q.idle()
  assert.deepEqual(sent, [0, 1, 2])
  assert.equal(store.m.size, 0)
})

test('retries transient failures without reordering', async () => {
  const store = memoryStore()
  const sent = []
  let fails = 2
  const q = createChunkQueue({
    store, sleep: noSleep,
    upload: async (i) => { if (i.seq === 0 && fails-- > 0) throw new Error('offline'); sent.push(i.seq) },
  })
  q.push(item(0)); q.push(item(1))
  await q.idle()
  assert.deepEqual(sent, [0, 1])
})

test('permanent errors drop the chunk, call onPermanent, and keep going', async () => {
  const store = memoryStore()
  const sent = []
  const dropped = []
  const q = createChunkQueue({
    store, sleep: noSleep,
    onPermanent: (e) => dropped.push(e.code),
    upload: async (i) => {
      if (i.seq === 0) { const e = new Error('nope'); e.permanent = true; e.code = 'not_recording'; throw e }
      sent.push(i.seq)
    },
  })
  q.push(item(0)); q.push(item(1))
  await q.idle()
  assert.deepEqual(dropped, ['not_recording'])
  assert.deepEqual(sent, [1])
  assert.equal(store.m.size, 0)
})

test('idle resolves immediately when nothing is pending, and push before persist still counts as pending', async () => {
  const store = memoryStore()
  const q = createChunkQueue({ store, sleep: noSleep, upload: async () => {} })
  await q.idle()
  q.push(item(0)) // not awaited on purpose: recorder.onstop races the IndexedDB write
  assert.equal(q.pending, 1)
  await q.idle()
  assert.equal(q.pending, 0)
})

test('hydrate re-queues chunks left over from a previous page load, oldest seq first', async () => {
  const store = memoryStore()
  await store.put(item(2)); await store.put(item(0)); await store.put(item(1))
  const sent = []
  const q = createChunkQueue({ store, sleep: noSleep, upload: async (i) => { sent.push(i.seq) } })
  await q.hydrate()
  await q.idle()
  assert.deepEqual(sent, [0, 1, 2])
})

test('a permanent-error handler can ask to keep the chunk in the store (never destroy the only copy)', async () => {
  const store = memoryStore()
  const seen = []
  const q = createChunkQueue({
    store, sleep: noSleep,
    onPermanent: (e, it) => { seen.push(it.seq); return 'keep' },
    upload: async () => { const e = new Error('closed'); e.permanent = true; e.code = 'not_recording'; throw e },
  })
  q.push(item(0)); q.push(item(1))
  await q.idle()
  assert.deepEqual(seen, [0, 1])
  assert.equal(q.pending, 0)     // no longer retried in memory...
  assert.equal(store.m.size, 2)  // ...but still on disk for recovery
})
