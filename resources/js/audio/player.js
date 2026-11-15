/**
 * Plays the 24 kHz mono PCM16 audio Dyna speaks, gap-free, and can drop everything instantly when the person
 * interrupts. level() reads the live output volume (0..1) for the orb.
 */
export function createPlayer() {
  const ctx = new (window.AudioContext || window.webkitAudioContext)({ sampleRate: 24000 })
  const gain = ctx.createGain()
  const analyser = ctx.createAnalyser()
  analyser.fftSize = 512
  gain.connect(analyser)
  analyser.connect(ctx.destination)

  const sources = new Set()
  const samples = new Uint8Array(analyser.fftSize)
  let nextTime = 0

  return {
    /** @param {ArrayBuffer} buffer little-endian PCM16 */
    enqueue(buffer) {
      if (ctx.state === 'suspended') ctx.resume()
      const pcm = new Int16Array(buffer)
      if (!pcm.length) return
      const audio = ctx.createBuffer(1, pcm.length, 24000)
      const channel = audio.getChannelData(0)
      for (let i = 0; i < pcm.length; i++) channel[i] = pcm[i] / 0x8000

      const source = ctx.createBufferSource()
      source.buffer = audio
      source.connect(gain)
      const start = Math.max(ctx.currentTime + 0.02, nextTime)
      source.start(start)
      nextTime = start + audio.duration
      sources.add(source)
      source.onended = () => sources.delete(source)
    },

    /** Stop speaking right now. */
    flush() {
      for (const s of sources) { try { s.stop() } catch { /* already ended */ } }
      sources.clear()
      nextTime = 0
    },

    isPlaying: () => sources.size > 0,

    level() {
      analyser.getByteTimeDomainData(samples)
      let sum = 0
      for (const v of samples) { const d = (v - 128) / 128; sum += d * d }
      return Math.min(1, Math.sqrt(sum / samples.length) * 3)
    },

    close() {
      this.flush()
      ctx.close().catch(() => {})
    },
  }
}
