import { test } from 'node:test'
import assert from 'node:assert/strict'
import { run } from './post-override.mjs'

const NOW = new Date('2026-11-23T04:00:00.000Z')

function fakes() {
  const calls = { put: [], del: [], inval: [] }
  return {
    calls,
    deps: {
      now: () => NOW,
      bucket: 'status-bucket',
      put: async (args) => { calls.put.push(args) },
      del: async (args) => { calls.del.push(args) },
      invalidate: async (path) => { calls.inval.push(path) },
    },
  }
}

test('writes override.json with the message, impact, time and components', async () => {
  const { calls, deps } = fakes()
  await run(['--message', '  Atlas is down. We are on it.  ', '--impact', 'major', '--components', 'web,signin'], deps)

  assert.equal(calls.put.length, 1)
  const put = calls.put[0]
  assert.equal(put.Key, 'override.json')
  assert.equal(put.Bucket, 'status-bucket')
  assert.equal(put.ContentType, 'application/json')
  assert.equal(put.CacheControl, 'max-age=30')
  assert.deepEqual(JSON.parse(put.Body), {
    message: 'Atlas is down. We are on it.',
    impact: 'major',
    postedAt: NOW.toISOString(),
    componentIds: ['web', 'signin'],
  })
})

test('components are optional and default to an empty list (affects the whole banner)', async () => {
  const { calls, deps } = fakes()
  await run(['--message', 'Down', '--impact', 'critical'], deps)
  assert.deepEqual(JSON.parse(calls.put[0].Body).componentIds, [])
})

test('invalidates the cached file after writing', async () => {
  const { calls, deps } = fakes()
  await run(['--message', 'Down', '--impact', 'minor'], deps)
  assert.deepEqual(calls.inval, ['/override.json'])
})

test('rejects an unknown impact without writing', async () => {
  const { calls, deps } = fakes()
  await assert.rejects(() => run(['--message', 'Down', '--impact', 'apocalyptic'], deps), /impact/i)
  assert.equal(calls.put.length, 0)
})

test('rejects a missing or blank message without writing', async () => {
  const { calls, deps } = fakes()
  await assert.rejects(() => run(['--impact', 'major'], deps), /message/i)
  await assert.rejects(() => run(['--message', '   ', '--impact', 'major'], deps), /message/i)
  assert.equal(calls.put.length, 0)
})

test('rejects a message longer than 500 characters', async () => {
  const { calls, deps } = fakes()
  await assert.rejects(() => run(['--message', 'x'.repeat(501), '--impact', 'major'], deps), /500/)
  assert.equal(calls.put.length, 0)
})

test('--clear deletes override.json and invalidates it', async () => {
  const { calls, deps } = fakes()
  await run(['--clear'], deps)
  assert.deepEqual(calls.del, [{ Bucket: 'status-bucket', Key: 'override.json' }])
  assert.deepEqual(calls.inval, ['/override.json'])
  assert.equal(calls.put.length, 0)
})

test('the message is stored as plain text, never altered or escaped', async () => {
  const { calls, deps } = fakes()
  await run(['--message', 'Use <this> & that', '--impact', 'minor'], deps)
  assert.equal(JSON.parse(calls.put[0].Body).message, 'Use <this> & that')
})
