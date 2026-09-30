// Pure helpers for recording the online meeting (a browser tab's audio) together with the microphone.

// Tab-audio capture exists only in desktop Chromium. Firefox/Safari expose getDisplayMedia without audio,
// and phones cannot share a tab at all, so those users are pointed at "Upload a recording".
export function canCaptureTabAudio(nav = typeof navigator !== 'undefined' ? navigator : {}) {
  const ua = nav.userAgent || ''
  const mobile = /Android|iPhone|iPad|iPod|Mobile/i.test(ua)
  const chromium = /Chrome\/|Edg\//.test(ua)
  return !!nav.mediaDevices?.getDisplayMedia && chromium && !mobile
}

// Mic + tab audio → ONE mono stream, so a single MediaRecorder (and the existing pipeline) handles it.
export function mixStreams(ctx, micStream, tabStream) {
  const dest = ctx.createMediaStreamDestination()
  dest.channelCount = 1
  dest.channelCountMode = 'explicit'
  for (const s of [micStream, tabStream]) {
    const src = ctx.createMediaStreamSource(s)
    const gain = ctx.createGain()
    gain.gain.value = 1
    src.connect(gain)
    gain.connect(dest)
  }
  return dest.stream
}

export function tabMessage(e) {
  if (e?.name === 'NotAllowedError') return 'Sharing the meeting tab was cancelled or blocked. Allow it and choose the meeting tab, or untick "Also capture the online meeting".'
  return 'The meeting audio could not be captured.'
}
