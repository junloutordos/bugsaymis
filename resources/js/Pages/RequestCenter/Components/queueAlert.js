// Sound and vibration for a walk-in ticket. Browsers allow sound only after a tap, and the
// Inertia visit from the join page keeps this module alive, so that tap still counts.
let context = null

export function armSound() {
  const Audio = window.AudioContext || window.webkitAudioContext
  if (!Audio) return false
  context ??= new Audio()
  context.resume?.()
  return true
}

export const soundArmed = () => context?.state === 'running'

export function chime() {
  if (context) {
    ;[660, 880, 1175].forEach((hz, i) => {
      const osc = context.createOscillator()
      const gain = context.createGain()
      const at = context.currentTime + i * 0.22
      osc.frequency.value = hz
      gain.gain.setValueAtTime(0.25, at)
      gain.gain.exponentialRampToValueAtTime(0.001, at + 0.5)
      osc.connect(gain).connect(context.destination)
      osc.start(at)
      osc.stop(at + 0.5)
    })
  }
  navigator.vibrate?.([300, 120, 300, 120, 500]) // not on iPhone
}
