import test from 'node:test'
import assert from 'node:assert/strict'
import { NovaStream } from '../src/novaStream.js'

const enc = (obj) => ({ chunk: { bytes: new TextEncoder().encode(JSON.stringify(obj)) } })

/** A fake Bedrock client: records every event the adapter sends and lets the test push model events back. */
function fakeClient() {
  const sentEvents = []
  const outbox = []
  let wake
  let ended = false
  const api = {
    sentEvents,
    push: (obj) => { outbox.push(enc(obj)); wake?.() },
    end: () => { ended = true; wake?.() },
    async send(command) {
      ;(async () => {
        for await (const part of command.input.body) sentEvents.push(JSON.parse(new TextDecoder().decode(part.chunk.bytes)))
      })()
      return {
        body: (async function* () {
          while (true) {
            if (outbox.length) { yield outbox.shift(); continue }
            if (ended) return
            await new Promise((r) => { wake = r })
          }
        })(),
      }
    },
  }
  return api
}
const names = (events) => events.map((e) => Object.keys(e.event)[0])
const tick = () => new Promise((r) => setTimeout(r, 10))

test('start opens the stream with the session, prompt, system prompt and then the audio block', async () => {
  const client = fakeClient()
  const nova = new NovaStream({ client, modelId: 'amazon.nova-2-sonic-v1:0', systemPrompt: 'Be brief.', voiceId: 'matthew' })
  await nova.start()
  await tick()

  assert.deepEqual(names(client.sentEvents), ['sessionStart', 'promptStart', 'contentStart', 'textInput', 'contentEnd', 'contentStart'])
  assert.equal(client.sentEvents.at(-1).event.contentStart.type, 'AUDIO')
  await nova.close()
})

test('microphone audio becomes audioInput events', async () => {
  const client = fakeClient()
  const nova = new NovaStream({ client, modelId: 'm', systemPrompt: 's' })
  await nova.start()
  nova.audioIn(Buffer.from([5, 6]))
  await tick()

  assert.equal(client.sentEvents.at(-1).event.audioInput.content, Buffer.from([5, 6]).toString('base64'))
  await nova.close()
})

test('model output is emitted as audio, text, tool and interrupted events', async () => {
  const client = fakeClient()
  const nova = new NovaStream({ client, modelId: 'm', systemPrompt: 's' })
  const seen = []
  for (const name of ['audio', 'text', 'tool', 'interrupted', 'turnEnd']) nova.on(name, (v) => seen.push([name, v]))
  await nova.start()

  client.push({ event: { textOutput: { role: 'USER', content: 'how many staff' } } })
  client.push({ event: { audioOutput: { content: Buffer.from([1]).toString('base64') } } })
  client.push({ event: { toolUse: { toolUseId: 't1', toolName: 'ask_atlas', content: '{"question":"how many staff"}' } } })
  client.push({ event: { textOutput: { role: 'ASSISTANT', content: '{ "interrupted" : true }' } } })
  client.push({ event: { contentEnd: { type: 'AUDIO', stopReason: 'END_TURN' } } })
  await tick()

  assert.deepEqual(seen.map(([n]) => n), ['text', 'audio', 'tool', 'interrupted', 'turnEnd'])
  assert.deepEqual(seen[2][1], { id: 't1', name: 'ask_atlas', input: { question: 'how many staff' } })
  await nova.close()
})

test('a tool result is sent back as a TOOL content block', async () => {
  const client = fakeClient()
  const nova = new NovaStream({ client, modelId: 'm', systemPrompt: 's' })
  await nova.start()
  nova.toolResult('t1', { answer: 'There are 42.' })
  await tick()

  const tail = client.sentEvents.slice(-3)
  assert.deepEqual(names(tail), ['contentStart', 'toolResult', 'contentEnd'])
  assert.equal(JSON.parse(tail[1].event.toolResult.content).answer, 'There are 42.')
  await nova.close()
})

test('interrupt silences the rest of the current answer until the user speaks again', async () => {
  const client = fakeClient()
  const nova = new NovaStream({ client, modelId: 'm', systemPrompt: 's' })
  const audio = []
  nova.on('audio', (b) => audio.push(b))
  await nova.start()

  nova.interrupt()
  client.push({ event: { audioOutput: { content: Buffer.from([1]).toString('base64') } } })
  await tick()
  assert.equal(audio.length, 0)

  client.push({ event: { textOutput: { role: 'USER', content: 'next question' } } })
  client.push({ event: { audioOutput: { content: Buffer.from([2]).toString('base64') } } })
  await tick()
  assert.equal(audio.length, 1)
  await nova.close()
})

test('renew starts a new stream that replays the spoken history before audio resumes', async () => {
  const first = fakeClient()
  const second = fakeClient()
  const clients = [first, second]
  const nova = new NovaStream({ clientFactory: () => clients.shift(), modelId: 'm', systemPrompt: 'Be brief.' })
  await nova.start()
  first.push({ event: { textOutput: { role: 'USER', content: 'how many staff' } } })
  first.push({ event: { textOutput: { role: 'ASSISTANT', content: 'There are 42.' } } })
  await tick()

  await nova.renew()
  await tick()

  const roles = second.sentEvents.filter((e) => e.event.contentStart).map((e) => e.event.contentStart.role)
  assert.deepEqual(roles, ['SYSTEM', 'USER', 'ASSISTANT', 'USER'])
  assert.equal(second.sentEvents.find((e) => e.event.textInput?.content === 'how many staff') !== undefined, true)
  await nova.close()
})

test('a stream failure is reported as an error event', async () => {
  const client = { send: async () => ({ body: (async function* () { throw new Error('stream broke') })() }) }
  const nova = new NovaStream({ client, modelId: 'm', systemPrompt: 's' })
  const errors = []
  nova.on('error', (e) => errors.push(e.message))
  await nova.start()
  await tick()

  assert.deepEqual(errors, ['stream broke'])
})
