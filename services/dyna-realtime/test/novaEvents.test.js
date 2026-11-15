import test from 'node:test'
import assert from 'node:assert/strict'
import { startEvents, audioStartEvent, audioInputEvent, toolResultEvents, endEvents, parseOutputEvent, ASK_ATLAS_TOOL } from '../src/novaEvents.js'

const names = (events) => events.map((e) => Object.keys(e.event)[0])

test('startEvents sends sessionStart, promptStart with the tool, then the system prompt as a SYSTEM text block', () => {
  const events = startEvents({ promptName: 'p1', systemPrompt: 'Be brief.', voiceId: 'matthew' })
  assert.deepEqual(names(events), ['sessionStart', 'promptStart', 'contentStart', 'textInput', 'contentEnd'])

  const prompt = events[1].event.promptStart
  assert.equal(prompt.promptName, 'p1')
  assert.equal(prompt.audioOutputConfiguration.sampleRateHertz, 24000)
  assert.equal(prompt.audioOutputConfiguration.voiceId, 'matthew')
  assert.equal(prompt.toolConfiguration.tools[0].toolSpec.name, 'ask_atlas')
  assert.equal(events[2].event.contentStart.role, 'SYSTEM')
  assert.equal(events[3].event.textInput.content, 'Be brief.')
})

test('audio is one USER audio content block at 16 kHz and each frame is a base64 audioInput', () => {
  const start = audioStartEvent({ promptName: 'p1', contentName: 'a1' })
  assert.equal(start.event.contentStart.type, 'AUDIO')
  assert.equal(start.event.contentStart.role, 'USER')
  assert.equal(start.event.contentStart.audioInputConfiguration.sampleRateHertz, 16000)

  const frame = audioInputEvent({ promptName: 'p1', contentName: 'a1', pcm: Buffer.from([1, 2, 3]) })
  assert.equal(frame.event.audioInput.content, Buffer.from([1, 2, 3]).toString('base64'))
})

test('a tool result is a TOOL content block carrying the JSON as text', () => {
  const events = toolResultEvents({ promptName: 'p1', contentName: 't1', toolUseId: 'tu1', result: { answer: 'Hello' } })
  assert.deepEqual(names(events), ['contentStart', 'toolResult', 'contentEnd'])
  assert.equal(events[0].event.contentStart.role, 'TOOL')
  assert.equal(events[0].event.contentStart.toolResultInputConfiguration.toolUseId, 'tu1')
  assert.equal(JSON.parse(events[1].event.toolResult.content).answer, 'Hello')
})

test('endEvents closes the audio block, the prompt and the session in order', () => {
  assert.deepEqual(names(endEvents({ promptName: 'p1', contentName: 'a1' })), ['contentEnd', 'promptEnd', 'sessionEnd'])
})

test('parseOutputEvent understands audio, text, tool use and interruption', () => {
  assert.deepEqual(parseOutputEvent({ event: { audioOutput: { content: Buffer.from([9]).toString('base64') } } }), { type: 'audio', pcm: Buffer.from([9]) })
  assert.deepEqual(parseOutputEvent({ event: { textOutput: { role: 'USER', content: 'hello' } } }), { type: 'text', role: 'user', text: 'hello' })
  assert.deepEqual(parseOutputEvent({ event: { toolUse: { toolUseId: 't', toolName: 'ask_atlas', content: '{"question":"q"}' } } }), { type: 'tool', id: 't', name: 'ask_atlas', input: { question: 'q' } })
  assert.deepEqual(parseOutputEvent({ event: { textOutput: { role: 'ASSISTANT', content: '{ "interrupted" : true }' } } }), { type: 'interrupted' })
  assert.equal(parseOutputEvent({ event: { usageEvent: {} } }), null)
})

test('parseOutputEvent recognises the end of the assistant turn', () => {
  assert.deepEqual(parseOutputEvent({ event: { contentEnd: { type: 'AUDIO', stopReason: 'END_TURN' } } }), { type: 'turnEnd' })
  assert.deepEqual(parseOutputEvent({ event: { contentEnd: { type: 'AUDIO', stopReason: 'INTERRUPTED' } } }), { type: 'interrupted' })
  assert.equal(parseOutputEvent({ event: { contentEnd: { type: 'TEXT', stopReason: 'PARTIAL_TURN' } } }), null)
})

test('the ask_atlas tool tells the model to use it for every Atlas question', () => {
  assert.match(ASK_ATLAS_TOOL.toolSpec.description, /every question about Atlas/i)
  assert.equal(JSON.parse(ASK_ATLAS_TOOL.toolSpec.inputSchema.json).required[0], 'question')
})

test('the voice prompt asks for a calm, unhurried tone and sampling is kept low', async () => {
  const { VOICE_SYSTEM_PROMPT } = await import('../src/server.js')
  assert.match(VOICE_SYSTEM_PROMPT, /calm/i)
  const events = startEvents({ promptName: 'p1', systemPrompt: 'x' })
  assert.ok(events[0].event.sessionStart.inferenceConfiguration.temperature <= 0.5)
  assert.equal(events[1].event.promptStart.audioOutputConfiguration.voiceId, 'tiffany')
})
