/*
 * Pure builders/parsers for Amazon Nova 2 Sonic's bidirectional-stream events, written from the AWS docs
 * (sonic-input-events / sonic-getting-started). They are covered by unit tests but NOT yet verified against the live
 * service: that is what the Phase 2 language/latency prototype is for.
 */

export const ASK_ATLAS_TOOL = {
  toolSpec: {
    name: 'ask_atlas',
    description:
      'Answers every question about Atlas, the campus management system: how modules work, how to do something, the '
      + "user's own data, campus data they are allowed to see, and tasks such as reminders or preparing a leave form. "
      + 'Call it for every question about Atlas; never answer Atlas questions yourself. Pass the question exactly as '
      + 'the user said it. Say the answer back briefly in plain speech.',
    inputSchema: {
      json: JSON.stringify({
        type: 'object',
        properties: { question: { type: 'string', description: "The user's question or request, in their own words." } },
        required: ['question'],
      }),
    },
  },
}

const ev = (name, body) => ({ event: { [name]: body } })

export function startEvents({ promptName, systemPrompt, voiceId = 'matthew', contentName = 'system' }) {
  return [
    ev('sessionStart', {
      inferenceConfiguration: { maxTokens: 1024, topP: 0.9, temperature: 0.7 },
      turnDetectionConfiguration: { endpointingSensitivity: 'MEDIUM' },
    }),
    ev('promptStart', {
      promptName,
      textOutputConfiguration: { mediaType: 'text/plain' },
      audioOutputConfiguration: { mediaType: 'audio/lpcm', sampleRateHertz: 24000, sampleSizeBits: 16, channelCount: 1, voiceId, encoding: 'base64', audioType: 'SPEECH' },
      toolUseOutputConfiguration: { mediaType: 'application/json' },
      toolConfiguration: { tools: [ASK_ATLAS_TOOL] },
    }),
    ev('contentStart', { promptName, contentName, type: 'TEXT', interactive: false, role: 'SYSTEM', textInputConfiguration: { mediaType: 'text/plain' } }),
    ev('textInput', { promptName, contentName, content: systemPrompt }),
    ev('contentEnd', { promptName, contentName }),
  ]
}

export function audioStartEvent({ promptName, contentName }) {
  return ev('contentStart', {
    promptName, contentName, type: 'AUDIO', interactive: true, role: 'USER',
    audioInputConfiguration: { mediaType: 'audio/lpcm', sampleRateHertz: 16000, sampleSizeBits: 16, channelCount: 1, audioType: 'SPEECH', encoding: 'base64' },
  })
}

export function audioInputEvent({ promptName, contentName, pcm }) {
  return ev('audioInput', { promptName, contentName, content: Buffer.from(pcm).toString('base64') })
}

export function toolResultEvents({ promptName, contentName, toolUseId, result }) {
  return [
    ev('contentStart', { promptName, contentName, interactive: false, type: 'TOOL', role: 'TOOL', toolResultInputConfiguration: { toolUseId, type: 'TEXT', textInputConfiguration: { mediaType: 'text/plain' } } }),
    ev('toolResult', { promptName, contentName, content: JSON.stringify(result) }),
    ev('contentEnd', { promptName, contentName }),
  ]
}

export function endEvents({ promptName, contentName }) {
  return [ev('contentEnd', { promptName, contentName }), ev('promptEnd', { promptName }), ev('sessionEnd', {})]
}

/** @returns {{type:'turnEnd'}|{type:'audio',pcm:Buffer}|{type:'text',role:string,text:string}|{type:'tool',id:string,name:string,input:object}|{type:'interrupted'}|null} */
export function parseOutputEvent(raw) {
  const e = raw?.event
  if (!e) return null

  if (e.audioOutput) return { type: 'audio', pcm: Buffer.from(e.audioOutput.content, 'base64') }

  if (e.textOutput) {
    // Nova signals "the user talked over me" as a text output holding {"interrupted": true}.
    if (/"interrupted"\s*:\s*true/.test(e.textOutput.content || '')) return { type: 'interrupted' }
    return { type: 'text', role: String(e.textOutput.role || '').toLowerCase(), text: e.textOutput.content }
  }

  // The model finished its spoken turn (END_TURN) or was cut off by the user (INTERRUPTED).
  if (e.contentEnd?.type === 'AUDIO') {
    if (e.contentEnd.stopReason === 'END_TURN') return { type: 'turnEnd' }
    if (e.contentEnd.stopReason === 'INTERRUPTED') return { type: 'interrupted' }
  }

  if (e.toolUse) {
    let input = {}
    try { input = JSON.parse(e.toolUse.content || '{}') } catch { /* leave empty: ask_atlas then reports a missing question */ }
    return { type: 'tool', id: e.toolUse.toolUseId, name: e.toolUse.toolName, input }
  }

  return null
}
