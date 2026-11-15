import { EventEmitter } from 'node:events'
import { randomUUID } from 'node:crypto'
import { BedrockRuntimeClient, InvokeModelWithBidirectionalStreamCommand } from '@aws-sdk/client-bedrock-runtime'
import { startEvents, audioStartEvent, audioInputEvent, toolResultEvents, endEvents, parseOutputEvent } from './novaEvents.js'

/** A queue the SDK can iterate as the request body: push() appends, end() finishes. */
class EventQueue {
  constructor() { this.items = []; this.waiting = null; this.done = false }
  push(obj) {
    if (this.done) return
    this.items.push({ chunk: { bytes: new TextEncoder().encode(JSON.stringify(obj)) } })
    this.waiting?.()
  }
  end() { this.done = true; this.waiting?.() }
  async *[Symbol.asyncIterator]() {
    while (true) {
      if (this.items.length) { yield this.items.shift(); continue }
      if (this.done) return
      await new Promise((resolve) => { this.waiting = resolve })
    }
  }
}

/**
 * Amazon Nova 2 Sonic over Bedrock's bidirectional stream, behind the small interface session.js expects:
 * audioIn / toolResult / interrupt / renew / close, emitting 'audio' 'text' 'tool' 'interrupted' 'error'.
 * UNVERIFIED against the live service (see novaEvents.js). Swap this file for a Transcribe+Polly adapter with the
 * same interface if the Phase 2 language prototype says Nova is not good enough for Filipino speakers.
 */
export class NovaStream extends EventEmitter {
  constructor({ client, clientFactory, region = 'ap-northeast-1', modelId = 'amazon.nova-2-sonic-v1:0', systemPrompt, voiceId = 'matthew' }) {
    super()
    this.clientFactory = clientFactory ?? (() => client ?? new BedrockRuntimeClient({ region }))
    this.modelId = modelId
    this.systemPrompt = systemPrompt
    this.voiceId = voiceId
    this.history = []
    this.queue = null
    this.suppressAudio = false
    this.closed = false
  }

  async start() {
    this.generation = (this.generation ?? 0) + 1
    const generation = this.generation
    this.promptName = randomUUID()
    this.audioName = randomUUID()
    this.queue = new EventQueue()

    for (const e of startEvents({ promptName: this.promptName, systemPrompt: this.systemPrompt, voiceId: this.voiceId })) this.queue.push(e)
    for (const m of this.history) this.pushHistory(m)
    this.queue.push(audioStartEvent({ promptName: this.promptName, contentName: this.audioName }))

    const client = this.clientFactory()
    const response = await client.send(new InvokeModelWithBidirectionalStreamCommand({ modelId: this.modelId, body: this.queue }))
    this.consume(response.body, generation)
  }

  audioIn(pcm) {
    if (!this.closed) this.queue?.push(audioInputEvent({ promptName: this.promptName, contentName: this.audioName, pcm }))
  }

  toolResult(toolUseId, result) {
    for (const e of toolResultEvents({ promptName: this.promptName, contentName: randomUUID(), toolUseId, result })) this.queue?.push(e)
  }

  /** The user pressed "stop speaking": drop the rest of this answer's audio until they speak again. */
  interrupt() {
    this.suppressAudio = true
  }

  /** Before Nova's 8-minute connection limit: open a fresh stream that replays what was said, then switch over. */
  async renew() {
    const previous = { queue: this.queue, promptName: this.promptName, audioName: this.audioName }
    await this.start() // bumps the generation, so the old stream's output is ignored from here on
    if (previous.queue) {
      for (const e of endEvents({ promptName: previous.promptName, contentName: previous.audioName })) previous.queue.push(e)
      previous.queue.end()
    }
  }

  async close() {
    if (this.closed) return
    this.closed = true
    if (this.queue) {
      for (const e of endEvents({ promptName: this.promptName, contentName: this.audioName })) this.queue.push(e)
      this.queue.end()
    }
  }

  pushHistory({ role, text }) {
    const contentName = randomUUID()
    const r = role === 'assistant' ? 'ASSISTANT' : 'USER'
    this.queue.push({ event: { contentStart: { promptName: this.promptName, contentName, type: 'TEXT', interactive: false, role: r, textInputConfiguration: { mediaType: 'text/plain' } } } })
    this.queue.push({ event: { textInput: { promptName: this.promptName, contentName, content: text } } })
    this.queue.push({ event: { contentEnd: { promptName: this.promptName, contentName } } })
  }

  async consume(body, generation) {
    try {
      for await (const part of body) {
        if (this.closed || generation !== this.generation) return
        const bytes = part?.chunk?.bytes
        if (!bytes) continue
        const event = parseOutputEvent(JSON.parse(new TextDecoder().decode(bytes)))
        if (!event) continue

        if (event.type === 'audio') {
          if (!this.suppressAudio) this.emit('audio', event.pcm)
        } else if (event.type === 'text') {
          if (event.role === 'user') this.suppressAudio = false // the user is speaking again
          this.history.push({ role: event.role === 'assistant' ? 'assistant' : 'user', text: event.text })
          this.emit('text', { role: event.role, text: event.text })
        } else if (event.type === 'tool') {
          this.suppressAudio = false
          this.emit('tool', { id: event.id, name: event.name, input: event.input })
        } else if (event.type === 'interrupted') {
          this.emit('interrupted')
        } else if (event.type === 'turnEnd') {
          this.emit('turnEnd')
        }
      }
    } catch (error) {
      if (!this.closed && generation === this.generation) this.emit('error', error)
    }
  }
}
