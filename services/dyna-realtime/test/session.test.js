import test from 'node:test'
import assert from 'node:assert/strict'
import { EventEmitter } from 'node:events'
import { createSession } from '../src/session.js'

class FakeNova extends EventEmitter {
  constructor() { super(); this.audio = []; this.results = []; this.interrupted = 0; this.closed = false; this.renewed = 0 }
  audioIn(buf) { this.audio.push(buf) }
  toolResult(id, json) { this.results.push([id, json]) }
  interrupt() { this.interrupted++ }
  async renew() { this.renewed++ }
  async close() { this.closed = true }
}

const make = (over = {}) => {
  const nova = new FakeNova()
  const sent = []
  const closed = []
  const session = createSession({
    userId: 7, sessionId: 's1', nova,
    send: (frame) => sent.push(frame),
    onClose: (why) => closed.push(why),
    askAtlas: async () => ({ answer: 'There are 42 employees.' }),
    idleMs: 1000, renewMs: 5000, maxMs: 60000,
    ...over,
  })
  assert.deepEqual(sent.map((f) => JSON.parse(f)), [{ type: 'state', state: 'listening' }]) // a new session starts listening
  sent.length = 0
  return { nova, sent, closed, session }
}
const json = (sent) => sent.filter((f) => typeof f === 'string').map((f) => JSON.parse(f))

test('audio from the browser goes to Nova and audio from Nova goes back as a binary frame with a speaking state', () => {
  const { nova, sent, session } = make()
  session.pushAudio(Buffer.from([1, 2]))
  assert.deepEqual(nova.audio, [Buffer.from([1, 2])])

  nova.emit('audio', Buffer.from([9, 9]))
  assert.ok(Buffer.isBuffer(sent.find((f) => Buffer.isBuffer(f))))
  assert.deepEqual(json(sent).map((m) => m.type + ':' + (m.state ?? '')), ['state:speaking'])
})

test('captions are relayed with their role and finality', () => {
  const { nova, sent } = make()
  nova.emit('text', { role: 'user', text: 'how many staff?' })
  assert.deepEqual(json(sent)[0], { type: 'caption', role: 'user', text: 'how many staff?' })
})

test('an ask_atlas tool call shows thinking, asks Laravel as that user, and hands the answer back to Nova', async () => {
  const calls = []
  const { nova, sent } = make({ askAtlas: async (args) => { calls.push(args); return { answer: 'There are 42 employees.' } } })

  nova.emit('tool', { id: 'tu1', name: 'ask_atlas', input: { question: 'how many staff?' } })
  await new Promise((r) => setImmediate(r))

  assert.deepEqual(calls[0], { userId: 7, sessionId: 's1', question: 'how many staff?' })
  assert.deepEqual(json(sent).find((m) => m.type === 'state'), { type: 'state', state: 'thinking' })
  assert.deepEqual(nova.results[0], ['tu1', { answer: 'There are 42 employees.' }])
})

test('a pending action and a navigation from Laravel reach the browser as events', async () => {
  const { nova, sent } = make({ askAtlas: async () => ({ answer: 'Please confirm.', pending_action_id: 'abc', preview: { title: 'T' }, needs_confirmation: true, navigate: { url: '/x', label: 'X' } }) })
  nova.emit('tool', { id: 'tu1', name: 'ask_atlas', input: { question: 'remind me' } })
  await new Promise((r) => setImmediate(r))

  const msgs = json(sent)
  assert.equal(msgs.find((m) => m.type === 'action').pending_action_id, 'abc')
  assert.equal(msgs.find((m) => m.type === 'navigate').url, '/x')
})

test('cards reach the browser as a blocks event and Nova is only told they are on screen', async () => {
  const cards = [{ type: 'table', title: 'T', columns: ['A'], rows: [['1']] }]
  const { nova, sent } = make({ askAtlas: async () => ({ answer: 'Here you go.', blocks: cards }) })
  nova.emit('tool', { id: 'tu1', name: 'ask_atlas', input: { question: 'show' } })
  await new Promise((r) => setImmediate(r))

  assert.deepEqual(json(sent).find((m) => m.type === 'blocks'), { type: 'blocks', blocks: cards })
  assert.deepEqual(nova.results[0], ['tu1', { answer: 'Here you go.', cards_shown: 1 }])
})

test('an unknown tool or a failing ask returns an error result instead of hanging the conversation', async () => {
  const { nova } = make({ askAtlas: async () => { throw new Error('boom') } })
  nova.emit('tool', { id: 'a', name: 'ask_atlas', input: { question: 'q' } })
  nova.emit('tool', { id: 'b', name: 'something_else', input: {} })
  await new Promise((r) => setImmediate(r))

  assert.equal(nova.results.length, 2)
  assert.ok(nova.results.every(([, r]) => typeof r.error === 'string'))
})

test('interrupt stops Nova and returns the browser to listening', () => {
  const { nova, sent, session } = make()
  session.interrupt()
  assert.equal(nova.interrupted, 1)
  assert.deepEqual(json(sent).pop(), { type: 'state', state: 'listening', interrupted: true })
})

test('Nova reporting an interruption (the user talked over it) also returns to listening', () => {
  const { nova, sent } = make()
  nova.emit('interrupted')
  assert.deepEqual(json(sent).pop(), { type: 'state', state: 'listening', interrupted: true })
})

test('when Dyna finishes speaking the browser goes back to listening', () => {
  const { nova, sent } = make()
  nova.emit('audio', Buffer.from([1]))
  nova.emit('turnEnd')
  assert.deepEqual(json(sent).map((m) => m.state), ['speaking', 'listening'])
  // A normal end of turn must NOT be flagged as an interruption: the browser would throw away speech still queued to play.
  assert.equal(json(sent).pop().interrupted, undefined)
  nova.emit('audio', Buffer.from([1])) // the next answer announces itself again
  assert.equal(json(sent).filter((m) => m.state === 'speaking').length, 2)
})

test('silence closes the session after the idle timeout and a close is reported once', async () => {
  const { closed, nova, session } = make({ idleMs: 20 })
  await new Promise((r) => setTimeout(r, 60))
  assert.deepEqual(closed, ['idle'])
  assert.equal(nova.closed, true)
  session.close('again')
  assert.deepEqual(closed, ['idle'])
})

test('audio keeps the session alive', async () => {
  const { closed, session } = make({ idleMs: 40 })
  for (let i = 0; i < 4; i++) { session.pushAudio(Buffer.from([0])); await new Promise((r) => setTimeout(r, 20)) }
  assert.deepEqual(closed, [])
  session.close('done')
  assert.deepEqual(closed, ['done'])
})

test('Dyna speaking or writing keeps the session alive even when the person is silent', async () => {
  const { closed, nova, session } = make({ idleMs: 40 })
  for (let i = 0; i < 5; i++) { nova.emit(i % 2 ? 'text' : 'audio', i % 2 ? { role: 'assistant', text: 'hi' } : Buffer.from([1])); await new Promise((r) => setTimeout(r, 20)) }
  assert.deepEqual(closed, [])
  session.close('done')
})

test('a slow Atlas answer is not cut off by the idle timeout', async () => {
  const { closed, nova, sent } = make({ idleMs: 30, askAtlas: async () => { await new Promise((r) => setTimeout(r, 80)); return { answer: 'finally' } } })
  nova.emit('tool', { id: 't', name: 'ask_atlas', input: { question: 'q' } })
  await new Promise((r) => setTimeout(r, 100)) // well past the 30 ms idle limit, shortly after the answer arrives
  assert.deepEqual(closed, [])
  assert.deepEqual(nova.results[0], ['t', { answer: 'finally' }])
})

test('the connection is renewed before the Nova limit', async () => {
  const { nova, session } = make({ renewMs: 20, idleMs: 10_000 })
  await new Promise((r) => setTimeout(r, 70))
  assert.ok(nova.renewed >= 1)
  session.close('done')
})

test('the hard session cap closes the session', async () => {
  const { closed } = make({ maxMs: 20, idleMs: 10_000 })
  await new Promise((r) => setTimeout(r, 60))
  assert.deepEqual(closed, ['max_duration'])
})

test('a Nova error is reported to the browser and ends the session', () => {
  const { nova, sent, closed } = make()
  nova.emit('error', new Error('stream broke'))
  assert.equal(json(sent).find((m) => m.type === 'error').message, "The voice connection dropped. Please try again.")
  assert.deepEqual(closed, ['nova_error'])
})
