/*
 * Microphone AudioWorklet for Dyna voice. Runs off the main thread.
 * - Downsamples the device rate (usually 48 kHz) to 16 kHz mono PCM16, the format the gateway/Nova expect.
 * - Voice gating: frames are only sent while someone is speaking, plus a short lead-in (so the first syllable is
 *   not clipped) and a trailing silence (so Nova can hear the end of the sentence). Silence is not billed.
 * - Posts {type:'level', level} about 20 times a second for the orb, and {type:'pcm', buffer} for audio frames.
 * The thresholds are first guesses: tune them in the Phase 2 language/latency prototype.
 */
const THRESHOLD = 0.012      // RMS (0..1) above which we call it speech
const HANGOVER_SECONDS = 1.2 // keep sending this long after speech stops
const PREROLL_FRAMES = 8     // ~250 ms of lead-in
const FRAME_SAMPLES = 512    // 32 ms at 16 kHz

class DynaMic extends AudioWorkletProcessor {
  constructor(options) {
    super()
    this.targetRate = options?.processorOptions?.targetRate || 16000
    this.ratio = sampleRate / this.targetRate
    this.pending = []        // downsampled floats not yet framed
    this.preroll = []        // recent frames while idle
    this.silenceFor = Infinity
    this.sinceLevel = 0
    this.pos = 0             // fractional read position into the incoming block
  }

  process(inputs) {
    const input = inputs[0]?.[0]
    if (!input) return true

    // Linear-interpolating downsample.
    for (; this.pos < input.length; this.pos += this.ratio) {
      const i = Math.floor(this.pos)
      const frac = this.pos - i
      const a = input[i]
      const b = input[i + 1] ?? a
      this.pending.push(a + (b - a) * frac)
    }
    this.pos -= input.length

    while (this.pending.length >= FRAME_SAMPLES) {
      const frame = this.pending.splice(0, FRAME_SAMPLES)
      let sum = 0
      for (const s of frame) sum += s * s
      const rms = Math.sqrt(sum / frame.length)

      this.sinceLevel += frame.length / this.targetRate
      if (this.sinceLevel >= 0.05) { this.sinceLevel = 0; this.port.postMessage({ type: 'level', level: Math.min(1, rms * 8) }) }

      const pcm = new Int16Array(frame.length)
      for (let i = 0; i < frame.length; i++) pcm[i] = Math.max(-1, Math.min(1, frame[i])) * 0x7fff

      if (rms >= THRESHOLD) {
        // Speech: flush the lead-in first, then this frame.
        for (const p of this.preroll) this.port.postMessage({ type: 'pcm', buffer: p.buffer }, [p.buffer])
        this.preroll = []
        this.silenceFor = 0
        this.port.postMessage({ type: 'pcm', buffer: pcm.buffer }, [pcm.buffer])
      } else if (this.silenceFor < HANGOVER_SECONDS) {
        this.silenceFor += frame.length / this.targetRate
        this.port.postMessage({ type: 'pcm', buffer: pcm.buffer }, [pcm.buffer])
      } else {
        this.preroll.push(pcm)
        if (this.preroll.length > PREROLL_FRAMES) this.preroll.shift()
      }
    }
    return true
  }
}

registerProcessor('dyna-mic', DynaMic)
